<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the launcher's "did composer install the tree I synced?" check.
 *
 * The check exists because of a shipped wrong dataset. Both sailantis packages
 * are composer PATH repositories declared as GLOBS with `canonical: false`:
 *
 *     "url": "../azera-framework*"
 *
 * Composer resolves a glob by picking a matching directory, and the directory it
 * picks need not be the one the launcher just synced. On 2026-12-03 a second
 * checkout named `../azera-framework-old-v060` was created beside the synced
 * `../azera-framework`; composer installed from the stray one while the launcher
 * stamped a ref read from the synced one. The result was a benchmark whose
 * version string named code that never ran.
 *
 * The original guard compared `composer.lock` against `vendor/composer/installed.json`.
 * That comparison PASSED throughout the mislabelling, because both files described
 * the same wrong directory. Comparing two records of the same wrong answer cannot
 * detect a wrong answer, so the guard now also resolves the installed package on
 * disk and refuses when it is not the synced sibling.
 *
 * The assertions below run the launcher's ACTUAL embedded PHP, extracted from
 * run-remote.ps1, against a temp tree. A copy of the logic here would pass
 * forever while the shipped check rotted, which is the failure this whole test
 * is about.
 */
final class RefcheckTreeTest extends TestCase
{
    private static function launcher(): string
    {
        return (string) file_get_contents(
            str_replace('\\', '/', dirname(__DIR__)) . '/scripts/run-remote.ps1'
        );
    }

    /**
     * The PowerShell here-string that carries the guard's PHP.
     *
     * The check is PHP in a FILE on the VM rather than an inline `php -r` string
     * precisely because inline PHP inside a double-quoted PowerShell string
     * destined for a double-quoted ssh argument gets its `$` expanded and its
     * quotes eaten before bash sees it. Extracting the here-string keeps this
     * test running the same bytes the VM runs.
     */
    private static function guardSource(): string
    {
        $ps1 = self::launcher();
        $open = "\$localCheck, @'";
        $at   = strpos($ps1, $open);

        self::assertNotFalse($at, 'the refcheck here-string is missing from run-remote.ps1');
        $start = $at + strlen($open);
        $end   = strpos($ps1, "\n'@", $start);
        self::assertNotFalse($end, 'the refcheck here-string is not terminated');

        $php = substr($ps1, $start, $end - $start);
        // The here-string OPENS with a newline (the `@'` terminator must end its
        // line), so the raw slice starts one line above the `<?php`. Left in
        // place that is a blank line before the tag, which makes PHP reject the
        // `declare(strict_types=1)` that follows as "not the very first statement".
        $php = ltrim($php);
        self::assertStringContainsString('<?php', $php, 'the extracted block is not PHP');
        self::assertSame(0, strpos($php, '<?php'), 'the extracted block must begin at the PHP open tag');

        return $php;
    }

    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $dir) {
            self::removeTree($dir);
        }
        $this->roots = [];
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            $entry->isLink() || $entry->isFile()
                ? @unlink($entry->getPathname())
                : @rmdir($entry->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Build a project tree with a lock/installed.json pair that AGREE, plus
     * package directories whose relationship the caller controls.
     *
     * @return array{root:string, synced:string, stray:string}
     */
    private function fixture(bool $linkToStray): array
    {
        $base = sys_get_temp_dir() . '/refcheck-' . bin2hex(random_bytes(6));
        $root = $base . '/azera-competition';
        $this->roots[] = $base;

        foreach (
            [
                $root . '/vendor/composer',
                $base . '/azera-framework/src',
                $base . '/clarity-engine/src',
                $base . '/azera-framework-stray/src',
            ] as $dir
        ) {
            mkdir($dir, 0777, true);
        }

        // The ref both records agree on. Agreement is the point: it is the state
        // the old guard called healthy while a different directory was installed.
        $lock = [
            'packages' => [
                ['name' => 'sailantis/azera-framework', 'dist' => ['reference' => '435b36bacdc0b01a4aa3ab984cc3d04f3dfee301']],
                ['name' => 'sailantis/clarity-engine',  'dist' => ['reference' => '46da0d6ff8f207fc501c65d5aed5d8c54c720c00']],
            ],
        ];
        $installed = ['packages' => $lock['packages']];

        file_put_contents($root . '/composer.lock', json_encode($lock));
        file_put_contents($root . '/vendor/composer/installed.json', json_encode($installed));

        $synced = $base . '/azera-framework';
        $stray  = $base . '/azera-framework-stray';
        mkdir($root . '/vendor/sailantis', 0777, true);

        // A path repository installs through a symlink to the sibling checkout;
        // reproduce that shape rather than copying, so realpath() is exercised.
        symlink($linkToStray ? $stray : $synced, $root . '/vendor/sailantis/azera-framework');
        symlink($base . '/clarity-engine', $root . '/vendor/sailantis/clarity-engine');

        return ['root' => $root, 'synced' => $synced, 'stray' => $stray];
    }

    /**
     * @return array{code:int, out:string}
     */
    private function runGuard(string $root): array
    {
        $script = sys_get_temp_dir() . '/refcheck-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($script, self::guardSource());

        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($root) . ' 2>&1';
            exec($cmd, $lines, $code);

            return ['code' => $code, 'out' => implode("\n", $lines)];
        } finally {
            @unlink($script);
        }
    }

    /**
     * The healthy case: installed package IS the synced sibling.
     *
     * Without this the negative test could pass for the wrong reason — a guard
     * that always fails is not a guard.
     */
    public function testTheSyncedTreeIsAccepted(): void
    {
        $f = $this->fixture(linkToStray: false);
        $r = $this->runGuard($f['root']);

        self::assertSame(0, $r['code'], "guard should exit 0, got {$r['code']}:\n{$r['out']}");
        self::assertStringContainsString('OK sailantis/azera-framework', $r['out']);
        self::assertStringContainsString('OK sailantis/clarity-engine', $r['out']);
        self::assertStringNotContainsString('WRONGTREE', $r['out']);
    }

    /**
     * The regression: a glob path repository resolving to a DIFFERENT directory.
     *
     * This is the exact 2026-12-03 failure. The lock and installed.json agree, so
     * the old lock-vs-installed check reported healthy and the run proceeded to
     * publish a figure under a version string the measured code could not back.
     */
    public function testAPackageInstalledFromAnotherDirectoryIsRefused(): void
    {
        $f = $this->fixture(linkToStray: true);
        $r = $this->runGuard($f['root']);

        self::assertStringContainsString(
            'WRONGTREE sailantis/azera-framework',
            $r['out'],
            "the guard must name the wrong tree:\n{$r['out']}"
        );
        // Non-zero exit as well as the line: the caller must not be able to miss
        // this by inspecting only one of the two signals.
        self::assertNotSame(0, $r['code'], 'a wrong tree must exit non-zero');
        // The message has to be actionable, so it must show both paths. realpath()
        // returns the platform's separators (backslashes on Windows), so compare
        // with them normalised rather than asserting a POSIX-only shape.
        $out = str_replace('\\', '/', $r['out']);
        self::assertStringContainsString(
            str_replace('\\', '/', $f['stray']),
            $out,
            'the installed path must be reported'
        );
        self::assertStringContainsString(
            str_replace('\\', '/', $f['synced']),
            $out,
            'the expected path must be reported'
        );

        // clarity-engine was correct in this fixture and must still be OK: a
        // per-package verdict, not a global one, or a single bad package would
        // hide which one it was.
        self::assertStringContainsString('OK sailantis/clarity-engine', $r['out']);
    }

    /**
     * The launcher must actually FAIL the run on the new verdicts.
     *
     * The guard printing WRONGTREE is worthless if the caller only inspects
     * `DRIFT`/`MISSING` — which is exactly what it used to do.
     */
    public function testTheLauncherFailsTheRunOnTheNewVerdicts(): void
    {
        $ps1 = self::launcher();

        self::assertMatchesRegularExpression(
            "/-match '\\^\\(DRIFT\\|MISSING\\|NOWHERE\\|WRONGTREE\\)'/",
            $ps1,
            'the verdict match must include NOWHERE and WRONGTREE, or the guard can print a '
                . 'failure the launcher ignores and the run proceeds'
        );
    }

    /**
     * Both records are still compared, because the tree check cannot see a stale lock.
     *
     * The realpath assertion answers "which directory"; it cannot answer "which
     * commit", because the directory has no `.git` (the sync excludes it). Keeping
     * both is what makes a stale lock and a wrong directory independently fatal.
     */
    public function testTheRefComparisonIsRetained(): void
    {
        $php = self::guardSource();

        self::assertStringContainsString("echo 'DRIFT '", $php, 'the lock-vs-installed ref check must remain');
        self::assertStringContainsString('realpath(', $php, 'the tree check must resolve paths, not compare strings');
    }
}
