<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the harness INVOCATION surface: which output path a run writes to,
 * whether its numbers can reach the published report, and whether the source
 * transfer can even deliver a binary archive on Windows.
 *
 * These are source-level assertions. They cannot prove a benchmark ran — they
 * pin the decisions that are expensive to get wrong: a smoke run that
 * overwrites the canonical dataset, or a smoke render that publishes 100x3
 * numbers over measured ones, is silent rather than loud.
 */
final class HarnessInvocationTest extends TestCase
{
    private static function repoRoot(): string
    {
        return str_replace('\\', '/', dirname(__DIR__));
    }

    private static function read(string $relative): string
    {
        $path = self::repoRoot() . '/' . $relative;
        self::assertFileExists($path, "{$relative} must exist");

        return (string) file_get_contents($path);
    }

    /** Extract one function/block body by its opening line, brace-matched. */
    private static function block(string $source, string $openingLine): string
    {
        $start = strpos($source, $openingLine);
        self::assertNotFalse($start, "expected to find: {$openingLine}");

        $depth = 0;
        $len   = strlen($source);
        for ($i = $start; $i < $len; $i++) {
            $c = $source[$i];
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }

        self::fail("unbalanced braces after: {$openingLine}");
    }

    public function testQuickRunsWriteToASmokePathNotTheCanonicalDataset(): void
    {
        $ps1 = self::read('scripts/run-remote.ps1');

        // Both -Run and -Run -Quick previously targeted results/real-deployments,
        // so a 100x3 sanity check silently replaced the measured dataset.
        self::assertStringContainsString(
            "if (\$Quick) { 'results/smoke-'",
            $ps1,
            'a quick run must write to a smoke-named output, not the canonical dataset'
        );
        self::assertStringContainsString(
            "else { 'results/real-deployments' }",
            $ps1,
            'the canonical output must be the NON-quick branch'
        );
    }

    public function testQuickFetchRendersWithoutPublishing(): void
    {
        $ps1  = self::read('scripts/run-remote.ps1');
        $body = self::block($ps1, 'function Get-Results {');

        $quickBranch = strpos($body, 'if ($Quick) {');
        $publish     = strpos($body, '--publish=framework');
        self::assertNotFalse($quickBranch, 'Get-Results must branch on -Quick');
        self::assertNotFalse($publish, 'the full run must publish');

        // The default report out dir is docs/benchmarks: publishing a smoke run
        // would overwrite the measured views (and the framework repo's copies)
        // with 100x3 numbers.
        self::assertGreaterThan(
            $quickBranch,
            $publish,
            '--publish must live in the non-quick branch only'
        );
        self::assertStringContainsString(
            '--out="results/$OutName-report"',
            $body,
            'a smoke render must go to a scratch dir, never docs/benchmarks'
        );
    }

    public function testFullRunStatesItsBudgetInsteadOfInheritingTheDefaults(): void
    {
        $ps1 = self::read('scripts/run-remote.ps1');

        // The defaults live in run-http.php; a silent default change must not
        // silently change what a published run measured.
        self::assertStringContainsString(
            "'--iterations-per-run=1000 --runs=10'",
            $ps1,
            'the canonical run must state its budget explicitly'
        );
    }

    public function testDatasetOverrideCanBeatAViewsPinnedDataset(): void
    {
        $src = self::read('scripts/report.php');

        // Without this, `--dataset=<path>` is silently ignored by every view
        // that names its own dataset, so rendering a smoke run re-prints the
        // PUBLISHED numbers while reporting success.
        self::assertStringContainsString(
            "'force-dataset'",
            $src,
            'report.php must accept --force-dataset'
        );
        self::assertStringContainsString(
            '($forceDataset || ($view[\'dataset\'] ?? null) === null)',
            $src,
            'the view-pin must yield to --force-dataset'
        );
    }

    public function testSourceSyncDoesNotPipeABinaryArchiveThroughTheShell(): void
    {
        $ps1  = self::read('scripts/run-remote.ps1');
        $body = self::block($ps1, 'function Sync-Source {');

        // PowerShell pipes a native command's stdout as TEXT, which corrupts a
        // tar stream ("does not look like a tar archive" on the remote end).
        self::assertStringNotContainsString(
            '| ssh',
            $body,
            'the tar stream must not be piped through PowerShell into ssh'
        );
        self::assertStringContainsString(
            'scp',
            $body,
            'the archive must be transferred with scp instead'
        );
        self::assertMatchesRegularExpression(
            '/tar\s+-C\s+\$Sailantis\s+-cf\s+\$tarFile/',
            $body,
            'tar must be written to a file, not to stdout'
        );
    }

    /**
     * The launcher must REJECT `-Name=value`, which PowerShell silently ignores.
     *
     * `powershell -File run-remote.ps1 -Apps=laravel` does not bind `-Apps`: the
     * token becomes a positional argument and every parameter keeps its DEFAULT.
     * On 2026-12-02 that turned an intended one-app scratch validation into a full
     * seven-app run writing results/real-deployments.json — silently, and toward
     * the most destructive possible outcome (widest run, canonical output).
     *
     * `PositionalBinding = $false` converts it into a "no such parameter" error.
     * Without CmdletBinding the stray token binds positionally and is discarded.
     */
    public function testTheLauncherRejectsEqualsFormArguments(): void
    {
        $ps1 = self::read('scripts/run-remote.ps1');

        self::assertMatchesRegularExpression(
            '/\[CmdletBinding\(PositionalBinding\s*=\s*\$false\)\]/',
            $ps1,
            'the launcher must disable positional binding so `-Apps=x` cannot be '
                . 'silently discarded and the defaults (all apps, canonical output) used instead'
        );

        // The attribute has to precede param() or it has no effect at all.
        self::assertLessThan(
            (int) strpos($ps1, 'param('),
            (int) strpos($ps1, '[CmdletBinding('),
            'CmdletBinding must be declared before param() to apply'
        );
    }

    /**
     * The http-bench deadline must be sized in REQUESTs, not in runs.
     *
     * `runHttpBench()` re-runs the whole probe list `$runs` times, and each probe
     * iteration issues `$itersPerRun` requests. The work is therefore
     * `$endpoints * $runs * $itersPerRun` requests, and a deadline that omits ANY
     * of the three factors is wrong by that factor.
     *
     * It was got wrong twice on 2026-12-02, each time by killing a healthy Laravel
     * block (~22 min of real work):
     *
     *   v1  max(120, $itersPerRun * $runs * 0.05)   -> 500 s   (blind to $endpoints)
     *   v2  max(300, $endpoints * $runs * 0.25)     -> 300 s   (blind to $itersPerRun)
     *
     * Asserting the factors individually is what makes the unit unambiguous: a test
     * that only checked "the deadline mentions $endpoints" passed on v2, which was
     * still 4x too small.
     */
    public function testTheHttpBenchDeadlineScalesWithEveryFactorOfTheWork(): void
    {
        $body = self::read('scripts/deploy-lib.php');
        $fn   = self::block($body, 'function runHttpBench(');

        // The parameter exists and defaults to 1, so a caller that forgets it
        // degrades to a conservative bound rather than failing to parse.
        self::assertMatchesRegularExpression(
            '/int \$endpoints = 1/',
            $fn,
            'runHttpBench() must take the block\'s endpoint count'
        );

        // The product must be computed and then used. Checking the three factors
        // together is the point: any subset reproduces one of the two failures.
        self::assertMatchesRegularExpression(
            '/\$requests\s*=\s*\$endpoints\s*\*\s*\$runs\s*\*\s*\$itersPerRun/',
            $fn,
            'the request count must multiply $endpoints, $runs AND $itersPerRun — '
                . 'omitting $itersPerRun undercounts by 1000x, omitting $endpoints by 23x'
        );

        self::assertMatchesRegularExpression(
            '/\$deadline\s*=\s*microtime\(true\)\s*\+\s*max\([^)]*\$requests[^)]*\)/s',
            $fn,
            'the deadline must be derived from the request count, not from runs alone'
        );
    }

    /**
     * The per-request budget must exceed the slowest entrant's real cost with margin.
     *
     * A guard that fires on a healthy block is worse than no guard: it aborted a
     * four-hour suite twice. Laravel's slowest measured endpoint sits near 5.9 ms,
     * so 0.05 s per request is ~9x headroom. Pinned so a "tighten it up" change has
     * to confront the number it is tightening below.
     */
    public function testThePerRequestDeadlineBudgetKeepsHeadroomOverTheSlowestEntrant(): void
    {
        $body = self::read('scripts/deploy-lib.php');
        $fn   = self::block($body, 'function runHttpBench(');

        self::assertMatchesRegularExpression(
            '/\$requests\s*\*\s*0\.05/',
            $fn,
            'the budget must stay 0.05 s/request: Laravel\'s slowest row is ~5.9 ms, '
                . 'so this is the margin that keeps the guard off healthy blocks'
        );
    }

    /**
     * Every caller must pass the endpoint count, or the scaling above is moot.
     *
     * Both app-path call sites forward their probe list size; the floor probe is
     * genuinely a single endpoint (`GET /` only) and passes nothing.
     */
    public function testTheAppPathPassesTheEndpointCountToTheBenchChild(): void
    {
        $src = self::read('scripts/run-http.php');

        self::assertMatchesRegularExpression(
            '/runHttpBench\([^;]*count\(\$appRequests\)\)/s',
            $src,
            'the full app block must forward how many endpoints it will probe'
        );
    }
}
