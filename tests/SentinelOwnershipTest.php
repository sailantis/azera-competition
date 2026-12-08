<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every sentinel row must be owned by exactly one route, and by the SAME id in
 * all seven apps.
 *
 * WHY THIS EXISTS. The three sentinel rows exist so each write endpoint can run
 * hundreds of times without growing the table: `POST /items` owns one row,
 * `POST /items-qb` another, `POST /api/items` a third. That only works while
 * each id is used by one route in every app.
 *
 * Phalcon broke it invisibly. Its `ApiController` reused `SENTINEL_ORM_ID`
 * (999999) for `POST /api/items` where the other six use 999998, so:
 *
 *   - its API row and its ORM row were the SAME row;
 *   - the row already existed after the first write, so Phalcon's API endpoint
 *     was measured doing an UPDATE where the others did an INSERT;
 *   - the response said "Created Item …" on an API route the other six label
 *     "API Item …", and bodies are compared across apps.
 *
 * None of that is visible in a results table: every app still produced a row.
 * It was found by deleting the sentinel and checking whether the write landed.
 *
 * The check is deliberately dumb — resolve the id each write action targets,
 * then require it to match the ownership map. A cleverer check would have to
 * understand seven ORMs to answer the same question.
 */
final class SentinelOwnershipTest extends TestCase
{
    /** The contract: one id per route, identical in every app. */
    private const OWNERSHIP = [
        '/items'     => 999999,
        '/items-qb'  => 999997,
        '/api/items' => 999998,
    ];

    /**
     * app key => [controller file, write method, route it serves].
     *
     * @return array<string, array{0:string,1:string,2:string}>
     */
    private static function writeActions(): array
    {
        return [
            'azera'           => ['apps/azera/Controllers/BenchController.php', 'createAction', '/items'],
            'azera-qb'        => ['apps/azera/Controllers/BenchController.php', 'createQbAction', '/items-qb'],
            'azera-api'       => ['apps/azera/Controllers/ApiController.php', 'createAction', '/api/items'],
            'laravel'         => ['apps/laravel/app/Http/Controllers/BenchController.php', 'create', '/items'],
            'laravel-qb'      => ['apps/laravel/app/Http/Controllers/BenchController.php', 'createQb', '/items-qb'],
            'laravel-api'     => ['apps/laravel/app/Http/Controllers/ApiController.php', 'create', '/api/items'],
            'symfony'         => ['apps/symfony/src/Controller/BenchController.php', 'create', '/items'],
            'symfony-qb'      => ['apps/symfony/src/Controller/BenchController.php', 'createQb', '/items-qb'],
            'symfony-api'     => ['apps/symfony/src/Controller/ApiController.php', 'create', '/api/items'],
            'spiral'          => ['apps/spiral/src/Controller/BenchController.php', 'create', '/items'],
            'spiral-qb'       => ['apps/spiral/src/Controller/BenchController.php', 'createQb', '/items-qb'],
            'spiral-api'      => ['apps/spiral/src/Controller/ApiController.php', 'create', '/api/items'],
            'cakephp'         => ['apps/cakephp/src/Controller/BenchController.php', 'create', '/items'],
            'cakephp-qb'      => ['apps/cakephp/src/Controller/BenchController.php', 'createQb', '/items-qb'],
            'cakephp-api'     => ['apps/cakephp/src/Controller/ApiController.php', 'create', '/api/items'],
            'phalcon'         => ['apps/phalcon/src/Controller/BenchController.php', 'createAction', '/items'],
            'phalcon-qb'      => ['apps/phalcon/src/Controller/BenchController.php', 'createQbAction', '/items-qb'],
            'phalcon-api'     => ['apps/phalcon/src/Controller/ApiController.php', 'createAction', '/api/items'],
            'codeigniter'     => ['apps/codeigniter/Controllers/Bench.php', 'create', '/items'],
            'codeigniter-qb'  => ['apps/codeigniter/Controllers/Bench.php', 'createQb', '/items-qb'],
            'codeigniter-api' => ['apps/codeigniter/Controllers/Api.php', 'create', '/api/items'],
        ];
    }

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

    private static function methodBody(string $source, string $method): ?string
    {
        $pattern = '~function\s+' . preg_quote($method, '~') . '\s*\([^)]*\)\s*(?::[^{;]+)?\{~';
        if (preg_match($pattern, $source, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = $m[0][1] + \strlen($m[0][0]);
        $depth = 1;
        $len   = \strlen($source);

        for ($i = $start; $i < $len; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                return substr($source, $start, $i - $start);
            }
        }

        return null;
    }

    /**
     * Every `const SENTINEL_* = <int>` declared anywhere in one app.
     *
     * Apps keep these in different places — azera and Phalcon in `Bootstrap`,
     * CakePHP in `Benchmark`, CI4 in each controller — so the registry is built
     * per app directory rather than per file.
     *
     * @return array<string,int>
     */
    private static function appConstants(string $appKey): array
    {
        $appDir = self::repoRoot() . '/apps/' . preg_replace('/-(api|qb)$/', '', $appKey);
        $out    = [];

        if (!is_dir($appDir)) {
            return $out;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($appDir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            if (preg_match_all('~const\s+(SENTINEL_\w+)\s*=\s*(\d+)~', $code, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as [, $name, $value]) {
                    $out[$name] = (int) $value;
                }
            }
        }

        return $out;
    }

    /**
     * The sentinel ids a write action actually targets: literal integers, plus
     * every `self::SENTINEL_X` / `Bootstrap::SENTINEL_X` resolved by value.
     *
     * Literals are included too, so a hard-coded typo in an otherwise
     * constant-using app cannot slip through.
     *
     * @param array<string,int> $constants
     * @return array<int,int>
     */
    private static function targetedIds(string $body, array $constants): array
    {
        $ids = [];

        if (preg_match_all('~\b(9999\d\d|888800)\b~', $body, $m) > 0) {
            foreach ($m[1] as $literal) {
                $ids[(int) $literal] = (int) $literal;
            }
        }

        if (preg_match_all('~\w+::(SENTINEL_\w+)~', $body, $m) > 0) {
            foreach ($m[1] as $name) {
                if (isset($constants[$name])) {
                    $ids[$constants[$name]] = $constants[$name];
                }
            }
        }

        ksort($ids);

        return $ids;
    }

    /**
     * The id a write action targets must be the one its route owns.
     */
    public function testEveryWriteActionTargetsTheRowItsRouteOwns(): void
    {
        $offenders = [];

        foreach (self::writeActions() as $app => [$file, $method, $route]) {
            $wanted = self::OWNERSHIP[$route];

            $body = self::methodBody(self::source($file), $method);

            if ($body === null) {
                $offenders[] = "{$app}: {$method}() not found in {$file}";
                continue;
            }

            $ids = self::targetedIds($body, self::appConstants($app));

            if (!isset($ids[$wanted])) {
                $offenders[] = sprintf(
                    '%s (%s::%s) targets [%s], expected %d for %s',
                    $app,
                    $file,
                    $method,
                    $ids === [] ? 'nothing' : implode(', ', array_keys($ids)),
                    $wanted,
                    $route,
                );
            }
        }

        self::assertSame(
            [],
            $offenders,
            "Each write endpoint owns ONE sentinel row, and the id must be the same in all\n"
            . "seven apps. A mismatch means two routes write the same row (so one of them\n"
            . "measures an UPDATE where the others measure an INSERT), or the row never gets\n"
            . "created at all:\n  " . implode("\n  ", $offenders)
        );
    }

    /**
     * The three ids must be distinct — sharing one collapses the rows the whole
     * comparison depends on.
     */
    public function testTheSentinelIdsAreDistinct(): void
    {
        self::assertCount(
            3,
            array_unique(array_values(self::OWNERSHIP)),
            'the three write routes must not share a sentinel row',
        );
    }

    /**
     * Phalcon's specific regression, pinned by name so it cannot come back.
     */
    public function testPhalconsApiControllerDoesNotReuseTheOrmSentinel(): void
    {
        $body = self::methodBody(
            self::source('apps/phalcon/src/Controller/ApiController.php'),
            'createAction',
        );

        self::assertNotNull($body, 'Phalcon ApiController::createAction is missing');
        self::assertStringNotContainsString(
            'SENTINEL_ORM_ID',
            (string) $body,
            'Phalcon POST /api/items used SENTINEL_ORM_ID, so it wrote the row POST /items '
            . 'owns: the row already existed, the endpoint measured an UPDATE, and the '
            . 'response was labelled "Created Item" instead of "API Item"'
        );
    }

    /**
     * The API write rows must label their title "API Item", not "Created Item".
     *
     * Bodies are compared across apps and the title is part of the body.
     */
    public function testApiWriteActionsUseTheApiTitlePrefix(): void
    {
        $offenders = [];

        foreach (self::writeActions() as $app => [$file, $method, $route]) {
            if ($route !== '/api/items') {
                continue;
            }

            $body = self::methodBody(self::source($file), $method);
            if ($body === null) {
                continue;
            }

            if (!str_contains($body, "'API Item '")) {
                $offenders[] = "{$app} ({$file}::{$method})";
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These API write actions do not build an 'API Item …' title:\n  "
            . implode("\n  ", $offenders)
        );
    }
}
