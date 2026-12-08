<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Compiler-keyed artefacts must not survive into a measured block.
 *
 * `data/cache` holds Clarity's compiled template classes and `data/aop` holds
 * Azera's generated proxies. Both are named after a compiler/generator VERSION,
 * both are gitignored (so a sync never refreshes them), and both are rebuilt on
 * the first request that needs them — i.e. inside the measurement, which is the
 * one place a rebuild must not happen.
 *
 * The measured failure: on 2026-12-02 `data/cache` held generation 33 (APCu
 * pointer cache, written by the 05:51 run) beside generation 36 (pointer cache
 * removed) and `data/aop` held a v7 proxy beside the v8 that replaced it. The
 * two `GET /` rows those runs produced (0.176 ms and 0.190 ms) stamped the same
 * framework ref, so the difference was unattributable.
 */
final class CompiledCachePurgeTest extends TestCase
{
    /**
     * The purge removes the compiler-keyed trees and nothing else.
     *
     * Asserted on the FILESYSTEM rather than on source text: the contract is
     * "these artefacts are gone and the seeded database is not", and a grep for
     * `unlink` would pass against a function that deletes the wrong paths.
     */
    public function testPurgeRemovesCompiledArtefactsAndKeepsTheDatabase(): void
    {
        $root = sys_get_temp_dir() . '/tmp-purge-' . bin2hex(random_bytes(6));
        foreach ([
            'data/cache/2a/aaa.php',
            'data/cache/2a/aaa.ptr',
            'data/aop/Proxy_deadbeef.php',
            'data/aop/Proxy_deadbeef.ptr',
        ] as $rel) {
            @mkdir(dirname($root . '/' . $rel), 0777, true);
            file_put_contents($root . '/' . $rel, 'artifact');
        }
        // The seeded database and any JSON state are NOT compiled code.
        file_put_contents($root . '/data/bench.sqlite', 'db');

        try {
            purgeCompiledCaches($root, 'azera');

            self::assertFileDoesNotExist($root . '/data/cache/2a/aaa.php');
            self::assertFileDoesNotExist($root . '/data/cache/2a/aaa.ptr');
            self::assertFileDoesNotExist($root . '/data/aop/Proxy_deadbeef.php');
            self::assertFileDoesNotExist($root . '/data/aop/Proxy_deadbeef.ptr');
            self::assertFileExists(
                $root . '/data/bench.sqlite',
                'the seeded SQLite database is re-seeded per block, not a compiled artefact'
            );
        } finally {
            @unlink($root . '/data/bench.sqlite');
            self::rmTree($root . '/data');
            @rmdir($root);
        }
    }

    /**
     * A non-Azera app is untouched.
     *
     * `data/` belongs to the Azera app in this repository. Purging it while
     * measuring someone else would delete state for an app that is not running,
     * which is how a "harness fix" turns into a cross-app contamination.
     */
    public function testPurgeLeavesOtherAppsAlone(): void
    {
        $root = sys_get_temp_dir() . '/tmp-purge-' . bin2hex(random_bytes(6));
        @mkdir($root . '/data/cache/2a', 0777, true);
        file_put_contents($root . '/data/cache/2a/aaa.php', 'artifact');

        try {
            purgeCompiledCaches($root, 'laravel');

            self::assertFileExists(
                $root . '/data/cache/2a/aaa.php',
                'the purge is Azera\'s; it must not reach into any block it was not asked to clear'
            );
        } finally {
            @unlink($root . '/data/cache/2a/aaa.php');
            self::rmTree($root . '/data');
            @rmdir($root);
        }
    }

    /**
     * The launcher clears these paths too, not only the in-run helper.
     *
     * The suite run purges per block, but a `-Quick`/`-BootOnly` block and any
     * code path that boots a server without the app loop never reach it. The
     * sync-then-clear step is where the two trees that made 2026-12-02
     * unattributable were actually left behind, so the launcher must name them.
     */
    public function testTheLauncherClearsTheCompilerKeyedTrees(): void
    {
        $src = (string) file_get_contents(
            str_replace('\\', '/', dirname(__DIR__)) . '/scripts/run-remote.ps1'
        );

        // The command is written as a PowerShell line-continued concatenation, so
        // `rm -rf` and the path list do not share a line. Scan the WINDOW that
        // follows the purge rather than one line: a same-line regex would pass
        // against a version that lists the paths somewhere else entirely.
        $start = strpos($src, 'rm -rf ');
        self::assertNotFalse($start, 'the sync must purge the excluded caches after the extract');
        $window = substr($src, $start, 600);

        self::assertStringContainsString(
            'data/cache',
            $window,
            'run-remote.ps1 must purge data/cache — Clarity\'s compiled templates are gitignored, '
                . 'so nothing else ever refreshes them'
        );
        self::assertStringContainsString(
            'data/aop',
            $window,
            'run-remote.ps1 must purge data/aop — the generated proxies are keyed by generator version too'
        );
    }

    private static function rmTree(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? self::rmTree($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
