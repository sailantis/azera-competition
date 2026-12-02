<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The Clarity homepage section is generated, published into another repository
 * and never read from this one.
 *
 * Same failure mode as HomepageSectionTest, for the other product page: a
 * mistake does not show up as a failing page here, it shows up as a wrong number
 * or a broken figure on the public site. What is pinned here is what differs
 * from the Azera section — the parts that made a second generator necessary
 * rather than a flag on the first:
 *
 *  1. THREE PAGES, ONE SWITCH. The section publishes the `entities`,
 *     `entities-array` and `mixed` shapes as switchable panels, and refuses a
 *     dataset that measured none of them rather than falling back to a
 *     different shape's numbers under the same heading. A page the dataset
 *     lacks is dropped from the strip.
 *  2. A PROGRESSIVE SWITCH. Every panel is rendered visible and the strip is
 *     driven only by bench-switch.ts, so a reader without JS sees the shapes
 *     stacked rather than a dead control. Tabs and panels must be one-for-one.
 *  3. PROVENANCE AND ALT TEXT, from the dataset. Every chart names the page it
 *     measured, and the alt text carries the same medians the rows carry.
 */
final class ClarityHomepageSectionTest extends TestCase
{
    private const DATASET = __DIR__ . '/../benchmarks/view-engine/view-engine-2026-11-12-v0.4.2-php85-jit-reval60-10000x30-items200.json';

    /** The scripts are plain global-function files, like the rest of the harness. */
    private static bool $loaded = false;

    public static function setUpBeforeClass(): void
    {
        if (!self::$loaded) {
            require_once __DIR__ . '/../scripts/clarity-homepage-report.php';
            self::$loaded = true;
        }
    }

    protected function setUp(): void
    {
        if (!is_file(self::DATASET)) {
            self::markTestSkipped('the view-engine dataset is not present');
        }
    }

    /** @return array{0:array<string,mixed>,1:list<array<string,mixed>>} */
    private function dataset(): array
    {
        return \veLoadDataset(self::DATASET);
    }

    /** @return array<string,list<array<string,mixed>>> page => rows, in CH_PAGES order */
    private function rowsByPage(array $results): array
    {
        $out = [];
        foreach (\CH_PAGES as $page) {
            $rows = \veRowsForPage($results, $page);
            if ($rows !== []) {
                $out[$page] = $rows;
            }
        }

        return $out;
    }

    private function section(): string
    {
        [$env, $results] = $this->dataset();
        $byPage = $this->rowsByPage($results);

        return \chSection($env, $byPage, '/x', \chCharts($env, $byPage));
    }

    // -- 1. Three pages, one switch -----------------------------------------

    public function testTheSectionDrawsEveryPublishedPage(): void
    {
        // The two access shapes lead as a pair, then the heavy page. A reorder
        // that separates Objects from Objects as arrays fails here.
        self::assertSame(['entities', 'entities-array', 'mixed'], \CH_PAGES);
        [$env, $results] = $this->dataset();
        self::assertSame(
            \CH_PAGES,
            array_keys($this->rowsByPage($results)),
            'the canonical dataset no longer carries every page the section publishes'
        );
    }

    public function testEveryChartIsNamedForThePageItMeasured(): void
    {
        [$env, $results] = $this->dataset();
        $byPage = $this->rowsByPage($results);
        $charts = \chCharts($env, $byPage);

        self::assertSame(\CH_PAGES, array_keys($charts), 'every page draws a chart set');
        foreach ($charts as $page => $byKind) {
            self::assertSame(
                ['render-time', 'warm-cost'],
                array_keys($byKind),
                "the two figures the {$page} page publishes — memory was dropped from the homepage "
                    . 'because one engine\'s outlier peak compressed every other bar'
            );
            foreach ($byKind as $kind => $svg) {
                self::assertStringContainsString(
                    \vePageLabel($page),
                    $svg,
                    "the {$page} {$kind} chart does not name the page it measured"
                );
            }
        }
    }

    public function testAChartFileIsNamedForThePageSoPagesCannotCollide(): void
    {
        $seen = [];
        foreach (\CH_PAGES as $page) {
            foreach (\chChartOrder() as $kind) {
                $file = \chChartFile($page, $kind);
                self::assertStringStartsWith('homepage-', $file);
                self::assertStringContainsString($page, $file, "the {$page}/{$kind} filename does not carry the page");
                self::assertArrayNotHasKey($file, $seen, "two chart files collide on {$file}");
                $seen[$file] = true;
            }
        }
    }

    // -- 2. A progressive switch --------------------------------------------

    public function testTheSectionEmitsASwitchOneForOneWithItsPanels(): void
    {
        $section = $this->section();

        self::assertStringContainsString('data-bench-panels', $section);
        self::assertStringContainsString('role="tablist"', $section);
        self::assertSame(
            preg_match_all('/class="bench-tab"/', $section),
            preg_match_all('/class="bench-panel"/', $section),
            'bench-switch.ts refuses a strip whose tabs and panels do not match one-for-one'
        );
        // Every panel's aria-controls must resolve to a tab in the same strip.
        preg_match_all('/id="([^"]+)-tab" aria-controls="([^"]+)"/', $section, $m, PREG_SET_ORDER);
        self::assertNotEmpty($m, 'no tab/panel relationship found');
        foreach ($m as $pair) {
            self::assertSame($pair[1], $pair[2], 'a tab controls a different panel than its name says');
        }
    }

    public function testTheSectionHidesNothingAtRenderTime(): void
    {
        $section = $this->section();

        // The switch is progressive: the markup shows every panel and only the
        // script may hide one. A hidden panel here would be invisible to a
        // reader whose bundle failed to load.
        self::assertStringNotContainsString('bench-hidden', $section);
        self::assertDoesNotMatchRegularExpression('/\shidden[\s>=]/', $section);
    }

    public function testTheFirstAcceptedPanelIsTheSelectedTab(): void
    {
        $section = $this->section();

        // Exactly one tab is selected, and it is the first: a selected tab that
        // was already dropped would leave the strip with none.
        self::assertSame(1, substr_count($section, 'aria-selected="true"'));
        $firstTab = strpos($section, 'class="bench-tab"');
        $selected = strpos($section, 'aria-selected="true"');
        $secondTab = strpos($section, 'class="bench-tab"', $firstTab + 1);
        self::assertTrue($selected > $firstTab && $selected < $secondTab, 'the selected tab is not the first');
    }

    // -- 3. Provenance and alt text -----------------------------------------

    public function testEveryTileNamesItsFigureAndSaysWhatItMeasures(): void
    {
        $section = $this->section();

        foreach (\chChartMeta() as $kind => $meta) {
            self::assertStringContainsString(\chEscape($meta['title']), $section, "no tile for {$kind}");
            // The note is LIVE TEXT beside an <img>, so a figure in it would be a
            // second copy of a number that nothing recomputes.
            self::assertDoesNotMatchRegularExpression(
                '/\d+(?:[.,]\d+)?\s*(?:ms|MB)\b/',
                $meta['note'],
                "the {$kind} tile's note states a measured figure"
            );
        }
        // Same rule for the per-panel description, which is live text too.
        foreach (\chPageMeta() as $page => $meta) {
            self::assertDoesNotMatchRegularExpression(
                '/\d+(?:[.,]\d+)?\s*(?:ms|MB)\b/',
                $meta['about'],
                "the {$page} panel's description states a measured figure"
            );
        }
    }

    public function testTheAltTextRepeatsTheMeasuredMedians(): void
    {
        [$env, $results] = $this->dataset();
        $rows = $this->rowsByPage($results)['mixed'];
        $clarity = null;
        foreach ($rows as $row) {
            if (($row['engine'] ?? '') === 'clarity') {
                $clarity = $row;
                break;
            }
        }
        self::assertNotNull($clarity, 'the dataset no longer measures clarity');

        $alt = \chAltText('render-time', $rows);
        self::assertStringContainsString(
            number_format((float) $clarity['median_ms'], 3) . ' ms',
            $alt,
            'the alt text must carry the median the chart draws'
        );
        self::assertStringContainsString('fastest first', $alt);
    }

    public function testTheAltTextIsOrderedByTheFigureItQuotes(): void
    {
        [$env, $results] = $this->dataset();
        $rows = $this->rowsByPage($results)['mixed'];
        $alt  = \chAltText('render-time', $rows);

        // Pull "Label 1.234 ms median" pairs in the order the sentence states
        // them, then check the figures ascend: the chart orders its rows by the
        // median, so a sentence in another order ranks them differently.
        preg_match_all('/([A-Za-z][A-Za-z0-9 ()]*?) (\d[\d,]*\.\d+) ms median/', $alt, $m);
        self::assertNotEmpty($m[2], 'no readings found in the alt text');

        $values = array_map(static fn(string $v): float => (float) str_replace(',', '', $v), $m[2]);
        $sorted = $values;
        sort($sorted);

        self::assertSame($sorted, $values, 'the alt text does not print the medians fastest first');
    }

    public function testTheConditionsLineComesFromTheDataset(): void
    {
        [$env] = $this->dataset();
        $line  = \chConditions($env);

        self::assertStringContainsString(number_format((int) $env['iterations_per_run']), $line);
        self::assertStringContainsString((string) (int) $env['runs'], $line);
        self::assertStringContainsString((string) $env['php_version'], $line);
        self::assertStringContainsString('OPcache', $line);
    }

    public function testTheConditionsLineOmitsWhatTheDatasetDidNotRecord(): void
    {
        $line = \chConditions(['iterations_per_run' => 1000, 'runs' => 10]);

        self::assertStringContainsString('1,000', $line);
        // No version clause and no OPcache clause. "PHP CLI" is the render
        // channel, not a provenance claim, so the assertion is on the VERSION
        // that a dataset which did not record one must not be given.
        self::assertDoesNotMatchRegularExpression('/PHP \d/', $line);
        self::assertStringNotContainsString('OPcache', $line);
    }

    /**
     * The footnote states the JIT setting, and only when the dataset recorded it.
     *
     * This is the claim that made the whole exercise worth doing: a JIT-on run
     * and a JIT-off run are not comparable, so a section that publishes figures
     * without saying which it measured cannot be compared with anything. The
     * clause comes from the SHARED renderer, so it is worded identically to the
     * published report's — and an older dataset without the keys must render
     * nothing rather than "off", which would be inventing an observation.
     */
    public function testTheConditionsLineStatesTheJitWhenTheDatasetRecordedIt(): void
    {
        [$env] = $this->dataset();

        // The committed dataset for this release was measured with the JIT on;
        // if it was not, the figures behind the homepage section were not taken
        // under the conditions they claim.
        self::assertTrue(
            $env['opcache_jit_enabled'] ?? null,
            'the dataset behind this section must have been measured with the JIT enabled'
        );
        self::assertStringContainsString('JIT: ' . $env['opcache_jit'], \chConditions($env));
        self::assertStringContainsString((string) $env['opcache_jit_buffer_size'], \chConditions($env));

        // Recorded-as-off still renders (it is a fact about the run), but a
        // dataset that says nothing gets no clause at all.
        $jitOff = \chConditions(['iterations_per_run' => 10, 'runs' => 1, 'opcache_jit' => 'disable', 'opcache_jit_buffer_size' => '64M', 'opcache_jit_enabled' => false]);
        self::assertStringContainsString('JIT: off', $jitOff);

        $silent = \chConditions(['iterations_per_run' => 10, 'runs' => 1]);
        self::assertStringNotContainsString('JIT', $silent, '"not recorded" must not be published as "off"');
    }

    /**
     * The footnote states the Clarity revalidate window, when the dataset has it.
     *
     * The window changes the Clarity bar and is invisible in the other engines'
     * rows, so a caption that omits it lets a reader compare two different
     * configurations without knowing it. A dataset measured before the key
     * existed must render nothing rather than "0", which would claim a
     * per-render check nobody performed.
     */
    public function testTheConditionsLineStatesTheClarityRevalidateWindow(): void
    {
        $withWindow = \chConditions([
            'iterations_per_run'       => 10,
            'runs'                     => 1,
            'clarity_revalidate_freq'  => 60,
        ]);
        self::assertStringContainsString('Clarity template revalidate: 60 s', $withWindow);

        // 0 is a distinct, meaningful configuration — spell it out, so it cannot
        // read as "recorded nothing".
        $everyRender = \AzeraCompetition\Report\Provenance::clarityRevalidateClause(['clarity_revalidate_freq' => 0]);
        self::assertStringContainsString('checked every render', $everyRender);

        // Not recorded => no clause at all.
        $silent = \chConditions(['iterations_per_run' => 10, 'runs' => 1]);
        self::assertStringNotContainsString('revalidate', $silent, '"not recorded" must not be published as a value');
    }

    public function testTheRenderedSectionIsDeterministic(): void
    {
        self::assertSame($this->section(), $this->section());
    }

    /**
     * A page the dataset did not measure is dropped from the strip.
     *
     * The fallback that matters is the one that does NOT happen: a missing page
     * must never be filled with another page's numbers under its heading. The
     * strip simply loses that tab, and the remaining tabs stay one-for-one with
     * their panels so bench-switch.ts still drives them.
     */
    public function testAPageTheDatasetLacksIsDroppedRatherThanFabricated(): void
    {
        [$env, $results] = $this->dataset();
        $full = $this->rowsByPage($results);
        $partial = $full;
        unset($partial['entities']);

        $section = \chSection($env, $partial, '/x', \chCharts($env, $partial));

        self::assertSame(2, preg_match_all('/class="bench-tab"/', $section));
        self::assertSame(2, preg_match_all('/class="bench-panel"/', $section));
        // Match the exact ids, not a prefix: `bench-clarity-entities` is a
        // substring of `bench-clarity-entities-array`, so a prefix assertion
        // fails as soon as both shapes are in the strip — and it would equally
        // have passed while the WRONG page was dropped.
        self::assertStringNotContainsString('id="bench-clarity-entities"', $section, 'a dropped page left a panel behind');
        self::assertStringNotContainsString('id="bench-clarity-entities-tab"', $section, 'a dropped page left a tab behind');
        self::assertStringContainsString('id="bench-clarity-entities-array"', $section, 'the remaining pages must still render');
    }

    /**
     * A chart URL carries a content stamp, because the browser will otherwise
     * keep serving the previous run's figure.
     *
     * These SVGs are served by RoadRunner's `static` middleware straight from
     * `public/`, so the PHP asset route never runs and the browser is free to
     * reuse what it has. That is exactly what happened: after a re-measure the
     * homepage still showed the old chart. The stamp must be a CONTENT hash —
     * a timestamp would churn a correct cache on every render and make the
     * generated partial non-deterministic.
     */
    public function testEveryChartUrlIsStampedWithItsContentVersion(): void
    {
        $section = $this->section();

        preg_match_all('/src="([^"]+)"/', $section, $m);
        self::assertNotEmpty($m[1], 'no charts found in the section');
        foreach ($m[1] as $src) {
            self::assertMatchesRegularExpression(
                '/\/homepage-[a-z-]+\.svg\?v=[0-9a-f]{10}$/',
                $src,
                "chart URL is not cache-busted: {$src}"
            );
        }
    }

    public function testTheStampChangesWhenTheChartChangesAndNotOtherwise(): void
    {
        self::assertSame(chChartVersion('<svg>A</svg>'), chChartVersion('<svg>A</svg>'));
        self::assertNotSame(chChartVersion('<svg>A</svg>'), chChartVersion('<svg>B</svg>'));

        // The stamp describes the BYTES, not the path, so it is a fixed-width hex
        // digest and carries nothing that would change on a re-render.
        self::assertMatchesRegularExpression('/^[0-9a-f]{10}$/', chChartVersion('<svg>A</svg>'));
    }

    /**
     * The default dataset must be a FULL run, and must be the JIT-ON headline.
     *
     * Two kinds of file sit beside the real ones and both are real measurements:
     *
     *  - `-local-` smoke datasets, whose budget is two orders of magnitude
     *    smaller, so picking one by mtime would publish a 300x run under a
     *    footnote claiming 10,000x.
     *  - `-nojit` A/B arms. These are full-budget and valid, and they are always
     *    NEWER than the headline they were measured against, so an mtime sort
     *    silently republishes the page on the slower arm. The charts name the PHP
     *    build but not the JIT setting, so nothing on the page would reveal it --
     *    which is why the selector refuses them by name rather than relying on a
     *    reader to notice.
     */
    public function testTheDefaultDatasetSkipsLocalSmokeRuns(): void
    {
        $chosen = \chDefaultDataset();
        if ($chosen === null) {
            self::markTestSkipped('no view-engine dataset present');
        }

        self::assertStringNotContainsString('-local-', basename($chosen));
        self::assertStringNotContainsString('-nojit', basename($chosen));
    }

    /**
     * The stale-chart sweep must cover pages that are NO LONGER published.
     *
     * The directory the homepage serves its charts from persists between
     * renders, so a chart this script stops drawing keeps being served at its
     * URL with nothing embedding it. The sweep is the only thing that removes
     * them.
     *
     * It used to iterate `CH_PAGES` — the pages still in the strip — which swept
     * exactly the charts that were about to be rewritten and silently LEFT the
     * charts of a page that had just been dropped. Removing `sample` from the
     * tabs on 2026-12-02 left three `homepage-sample-*.svg` files in `public/`,
     * still reachable and describing a shape the section no longer showed.
     *
     * Asserted on the SOURCE because the sweep only runs in the writing path,
     * and the failure is a stale FILE, which a renderer test cannot observe
     * without writing into the real homepage tree.
     */
    public function testTheStaleSweepCoversPagesThatWereRemovedFromTheStrip(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../scripts/clarity-homepage-report.php');

        self::assertMatchesRegularExpression(
            '/foreach \(glob\(\$chartsDir \. \'\/homepage-\*\.svg\'\)/',
            $src,
            'the sweep must glob the whole homepage-* family; iterating CH_PAGES leaves the '
                . 'charts of a just-removed page behind'
        );

        // The old shape: a glob built from the page key, inside a CH_PAGES loop.
        self::assertDoesNotMatchRegularExpression(
            '/foreach \(CH_PAGES as \$page\)\s*\{\s*foreach \(glob\(\$chartsDir \. \'\/homepage-\' \. \$page/s',
            $src,
            'sweeping per CH_PAGES page cannot remove a page that is no longer in CH_PAGES'
        );
    }
}
