<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use AzeraCompetition\Report\MarkdownReport;
use AzeraCompetition\Report\Provenance;
use AzeraCompetition\Report\ResultStore;
use PHPUnit\Framework\TestCase;

/**
 * Azera's TEMPLATE ENGINE is part of what a number measured, so it is stamped.
 *
 * The defect this covers: on 2026-12-02 two published `GET /` rows read 0.176 ms
 * and 0.190 ms and both stamped `Azera v0.7.0`. The framework ref was identical,
 * and the difference was the OTHER tree that ships with it — Clarity, whose
 * template cache on the VM held compiler generation 33 (APCu pointer cache) and
 * 36 (pointer cache removed) at the same time. Nothing in the dataset could tell
 * the two measurements apart, so the second number was a claim the data could not
 * back.
 *
 * These tests drive the LIBRARY and the RENDERER rather than reading the
 * committed dataset: a fixture cannot test the resolver that produced it, which
 * is the same lesson VersionStampTest records for the framework itself.
 */
final class AzeraDependencyProvenanceTest extends TestCase
{
    /**
     * The clarity ref comes from the LAUNCHER when it states one.
     *
     * The VM has no `.git` (the sync excludes it and deletes stale leftovers), so
     * the host that tarred the tree is the only party that knows which commit
     * shipped. Same rule, and same environment override, as azeraFrameworkRef().
     */
    public function testTheLaunchersClarityRefWins(): void
    {
        $scratch = self::scratchTree([
            'vendor/composer/installed.json' => json_encode([
                'packages' => [
                    ['name' => 'sailantis/clarity-engine', 'version' => 'dev-main'],
                ],
            ], JSON_PRETTY_PRINT),
        ]);

        // A checkout that WOULD answer, with a ref that is NOT the stated one.
        $repo = dirname($scratch) . '/clarity-engine';
        @mkdir($repo . '/.git', 0777, true);
        file_put_contents($repo . '/.git/HEAD', "ref: refs/heads/main\n");

        $previous = getenv('CLARITY_ENGINE_REF');
        putenv('CLARITY_ENGINE_REF=v0.7.0-1-g95e2339');
        try {
            $deps = azeraDependencies($scratch);

            self::assertSame(
                'v0.7.0-1-g95e2339',
                $deps['clarity']['ref'],
                'the launcher knows which Clarity tree it synced; a .git on the measured side is a stale leftover'
            );
        } finally {
            if ($previous === false) {
                putenv('CLARITY_ENGINE_REF');
            } else {
                putenv('CLARITY_ENGINE_REF=' . $previous);
            }
            @unlink($repo . '/.git/HEAD');
            @rmdir($repo . '/.git');
            @rmdir($repo);
            self::rmTree($scratch);
        }
    }

    /**
     * With no override and no checkout the ref is null rather than invented.
     *
     * A path repository records `dev-main`, which names no build. Recording that
     * as the build identity would be the "reproducible-looking and false" stamp
     * the version library already warns about, so the resolver must say "we could
     * not establish it" and let the renderer omit the clause.
     */
    public function testAnUnresolvableClarityBuildIsNullNotABranch(): void
    {
        $scratch = self::scratchTree([
            'vendor/composer/installed.json' => json_encode([
                'packages' => [
                    ['name' => 'sailantis/clarity-engine', 'version' => 'dev-main'],
                ],
            ], JSON_PRETTY_PRINT),
        ]);

        $previous = getenv('CLARITY_ENGINE_REF');
        putenv('CLARITY_ENGINE_REF');
        try {
            $deps = azeraDependencies($scratch);

            self::assertArrayHasKey('clarity', $deps, 'the engine must be recorded even when it cannot be identified');
            self::assertNull($deps['clarity']['ref'], 'no checkout and no override means the ref is unknown, not dev-main');
        } finally {
            if ($previous !== false) {
                putenv('CLARITY_ENGINE_REF=' . $previous);
            }
            self::rmTree($scratch);
        }
    }

    /**
     * The clause names the ENGINE and omits itself when unrecorded.
     *
     * Both halves matter. An empty clause is how a dataset that predates the
     * stamp is handled everywhere in this report ("not recorded" is never a
     * value), and a clause that fell back to `dev-main` would publish a branch
     * as if it were a build.
     */
    public function testTheClarityClauseStatesTheBuildAndVanishesWhenUnrecorded(): void
    {
        self::assertSame('', Provenance::clarityBuildClause([]), 'an unstamped dataset must print no clarity clause');
        self::assertSame(
            '',
            Provenance::clarityBuildClause(['azera_dependencies' => ['clarity' => ['version' => 'dev-main', 'ref' => null]]]),
            'a branch name is not a build identity and must not be printed as one'
        );

        self::assertSame(
            ' · clarity-engine `v0.7.0-1-g95e2339`',
            Provenance::clarityBuildClause([
                'azera_dependencies' => ['clarity' => ['version' => 'dev-main', 'ref' => 'v0.7.0-1-g95e2339']],
            ]),
            'the ref identifies the engine build and belongs on the measured line'
        );
    }

    /**
     * The rendered suite page carries the Clarity build beside the framework one.
     *
     * Asserted on the RENDERED page, because the defect was a published page that
     * named one of the two shipped trees. A resolver that stamps the dataset but
     * never reaches the prose would leave that page just as unbacked as before.
     */
    public function testTheRenderedPageNamesTheClarityBuild(): void
    {
        $manifest = require dirname(__DIR__) . '/scripts/report/views.php';
        $store    = ResultStore::load(dirname(__DIR__) . '/results/real-deployments.json');
        $md       = (new MarkdownReport($store, 'real-fpm', $manifest['views']['real-fpm']))
            ->render(sys_get_temp_dir() . '/tmp-azera-deps', 'svg/real-fpm');

        $clarity = $store->env()['azera_dependencies']['clarity'] ?? null;
        if (!is_array($clarity) || ($clarity['ref'] ?? null) === null) {
            self::markTestSkipped('the committed dataset predates the azera_dependencies stamp');
        }

        self::assertStringContainsString(
            'clarity-engine `' . $clarity['ref'] . '`',
            $md,
            'a page whose Azera rows were rendered through Clarity must name the engine build beside the framework build'
        );
    }

    /**
     * @param array<string,string> $files relative path => contents
     */
    private static function scratchTree(array $files): string
    {
        $root = sys_get_temp_dir() . '/tmp-azdeps-' . bin2hex(random_bytes(6));
        foreach ($files as $rel => $body) {
            $path = $root . '/' . $rel;
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $body);
        }

        return $root;
    }

    private static function rmTree(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? self::rmTree($f) : @unlink($f);
        }
        foreach (glob($dir . '/.[!.]*') ?: [] as $f) {
            is_dir($f) ? self::rmTree($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
