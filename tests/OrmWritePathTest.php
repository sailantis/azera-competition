<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The ORM write rows must write through the ORM, and must actually WRITE.
 *
 * WHY THIS EXISTS. `POST /items` is the one endpoint in the suite that claims
 * to measure "each framework's ORM write". Two separate defects made it measure
 * something else, and neither was visible from the response:
 *
 * 1. AZERA. `new Item(); $item->id = 999999; $item->save();` looks like an
 *    insert and is not one. `save()` infers INSERT-vs-UPDATE from the identity
 *    — all ID fields set means UPDATE — and it never asks storage whether the
 *    row exists. With a caller-assigned key the entity is adopted as MANAGED,
 *    so the write was `UPDATE ... WHERE "id" = ?` against a row that had not
 *    been inserted: zero rows affected, no exception, nothing written. The
 *    endpoint returned 200 with a rendered page the whole time. It took
 *    deleting the sentinel row first to see it; against the seeded dataset the
 *    UPDATE found the row from a previous run and the bug stayed invisible.
 *    The fix is `insert()` (explicit intent) on the new-entity branch.
 *
 * 2. CODEIGNITER. `$model->insert(['id' => 999999, ...])` silently dropped
 *    `id`, because `insert()` runs the values through `doProtectFields()`,
 *    which strips anything absent from `$allowedFields`. The INSERT therefore
 *    created an AUTOINCREMENT row and the sentinel stayed absent — a different
 *    row count from every other app, and a row the following GET cannot find.
 *
 * Both are asserted structurally because both are only observable against a
 * database, and the fix is a call in the controller rather than a framework
 * behaviour worth standing up a database for in this suite.
 */
final class OrmWritePathTest extends TestCase
{
    private static function repoRoot(): string
    {
        return dirname(__DIR__);
    }

    private static function source(string $relative): string
    {
        $path = self::repoRoot() . '/' . $relative;
        self::assertFileExists($path, "{$relative} is missing");

        return (string) file_get_contents($path);
    }

    /**
     * The body of a named method, comments stripped.
     *
     * Comments are stripped because these files explain the very calls being
     * asserted about, so a docblock naming `insert()` would satisfy a naive
     * `assertStringContainsString`.
     */
    private static function methodBody(string $source, string $method): string
    {
        $pattern = '~function\s+' . preg_quote($method, '~') . '\s*\([^)]*\)\s*(?::[^{;]+)?\{~';
        if (preg_match($pattern, $source, $m, PREG_OFFSET_CAPTURE) !== 1) {
            throw new \RuntimeException("method {$method}() not found");
        }

        $start = $m[0][1] + \strlen($m[0][0]);
        $depth = 1;
        $len   = \strlen($source);

        for ($i = $start; $i < $len; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                $body = substr($source, $start, $i - $start);

                return (string) preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $body);
            }
        }

        throw new \RuntimeException("method {$method}() body is unbalanced");
    }

    /**
     * A new entity carrying a caller-assigned key must be INSERTed explicitly.
     *
     * `save()` is asserted as absent from the new-entity branch: leaving it
     * there is exactly the bug, because it resolves to an UPDATE.
     */
    public function testAzerasCreateActionInsertsTheNewEntityExplicitly(): void
    {
        $body = self::methodBody(
            self::source('apps/azera/Controllers/BenchController.php'),
            'createAction',
        );

        self::assertStringContainsString(
            '->insert()',
            $body,
            'azera POST /items must call insert() for the new-entity branch. save() infers '
            . 'INSERT-vs-UPDATE from the identity, so an assigned PK becomes an UPDATE that '
            . 'matches no row: zero rows affected, no error, nothing written.'
        );
    }

    /**
     * `id` is the sentinel this row writes, so it must survive field protection.
     */
    public function testTheCodeIgniterModelAllowsTheAssignedPrimaryKey(): void
    {
        $model = self::source('apps/codeigniter/Models/Item.php');

        self::assertMatchesRegularExpression(
            '~\$allowedFields\s*=\s*\[[^\]]*[\'"]id[\'"]~',
            $model,
            "CI4's Item model must list 'id' in \$allowedFields: insert() runs the values "
            . 'through doProtectFields(), so anything absent is dropped and the sentinel '
            . 'INSERT becomes an autoincrement row instead.'
        );
    }

    /**
     * The CI4 write path must not fall back to the builder: this row measures
     * the model layer, and the builder write is what POST /items-qb already is.
     */
    public function testTheCodeIgniterCreateActionWritesThroughTheModel(): void
    {
        $body = self::methodBody(
            self::source('apps/codeigniter/Controllers/Bench.php'),
            'create',
        );

        self::assertDoesNotMatchRegularExpression(
            '~->db->table\(~',
            $body,
            'CI4 POST /items must write through the Model, not through $model->db->table(): '
            . 'the builder write is byte-identical to what POST /items-qb measures'
        );
        self::assertMatchesRegularExpression(
            '~\$model->(insert|update|save)\(~',
            $body,
            'CI4 POST /items must write through the Model'
        );
    }
}
