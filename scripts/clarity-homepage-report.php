<?php

declare(strict_types=1);

/**
 * azera-competition — Clarity engine homepage benchmarks section generator.
 *
 * Draws the benchmark section of Clarity's product page on the Sailantis
 * homepage from the SAME view-engine dataset the published comparison uses:
 * three charts of the `mixed` page, the Clarity partial the homepage includes,
 * and the prose and alt text beside them.
 *
 * WHY THIS IS A SCRIPT OF ITS OWN, like scripts/homepage-report.php
 *
 * scripts/view-engine-report.php publishes a VIEW: a Markdown page, an HTML
 * dashboard and the snippets consumer repositories embed. What the homepage
 * needs is a Clarity *partial* — a fragment with no front matter, included
 * inside a page the homepage owns — plus charts in the homepage's public asset
 * tree. None of that is a view, and teaching the report generator a second
 * output format to serve one caller would put the homepage's markup inside it.
 * This script reads the same dataset and reuses the report's chart functions,
 * so a product-page figure and the published report figure cannot disagree
 * about a number.
 *
 * WHY ONLY THE `mixed` PAGE
 *
 * The comparison covers four rendering shapes. `mixed` is the one a product
 * page leads with: it is the heavy page, where every flat value is emitted twice
 * (text and attribute) and every row contributes six field reads, with every
 * value HTML-special so the escape path does real work. Against the trivial
 * `sample` page the shapes rank engines by render noise; this one ranks them by
 * the per-access cost that actually separates them. The other three shapes stay
 * on the published page, one link away — a product page is a summary, not the
 * report.
 *
 * WHY NO TAB SWITCH
 *
 * The Azera and Volucer sections switch between ROUTES: three questions, one
 * visible at a time. Here there is one page and three questions about it, and
 * all three are short — a switch would hide two thirds of a section whose whole
 * value is the ranking being visible at a glance. So the tiles are simply
 * stacked, and no `data-bench-panels` attribute is emitted: bench-switch.ts
 * drives only strips that opt in, and a panel it cannot see it cannot hide.
 *
 * Usage:
 *   php scripts/clarity-homepage-report.php
 *   php scripts/clarity-homepage-report.php --dataset=benchmarks/view-engine/<run>.json
 *   php scripts/clarity-homepage-report.php --homepage=../sailantis-homepage --dry-run
 *   php scripts/clarity-homepage-report.php --help
 */

// Reuse, not a second implementation: the chart primitives live in SvgChart, the
// page/chart functions and the provenance wording in view-engine-report.php. That
// file guards its own driver behind an entry-point check, so requiring it here
// defines the functions without rendering anything.
require_once __DIR__ . '/view-engine-report.php';

// -----------------------------------------------------------------------------
// What the page shows
// -----------------------------------------------------------------------------

/**
 * The measured pages this section publishes, in tab order.
 *
 * THREE SHAPES, ONE SECTION. They are not interchangeable views of one number:
 * each changes what a render actually costs, so together they answer "how does
 * this engine behave on the page I am writing" rather than "who wins one
 * synthetic page".
 *
 * ORDER. The two access shapes lead as a pair — `Objects` then `Objects as
 * arrays` — because they are the same content in the same order with the same
 * values, held two ways, so the gap between them is the access shape and
 * nothing else. That comparison only reads when the two are adjacent. `Mixed`
 * follows as the heavy escape/loop page.
 *
 * This used to lead with the heavy page on the grounds that its per-access cost
 * is what separates the engines. True, but it made the pair non-adjacent and
 * left the section opening on a page whose figure is hard to read without the
 * rest.
 *
 * `sample` (published as `Nested loops`) is NOT in this strip, and its absence
 * is a decision rather than an oversight: it is the largest render in the set
 * and the easiest figure to misread out of context, and the docs page carries
 * it for a reader who wants the full four-shape comparison. `sample` remains
 * the DATASET's headline — every previously published Clarity figure was
 * measured on it — so it is still what the site page and the consumer repos
 * describe; it is just not one of these three tabs.
 *
 * Adding a page here is one edit plus its row in chPageMeta(); every chart file
 * name carries its page, so another cannot collide. A page the dataset did not
 * measure is DROPPED rather than rendered as an empty tab — bench-switch.ts
 * requires tabs and panels one-for-one before it drives a section at all.
 */
const CH_PAGES = ['entities', 'entities-array', 'mixed'];

/** Where the homepage serves the generated charts from (URL, not a path). */
const CH_CHART_URL = '/assets/images/clarity/benchmarks';

/**
 * The file inside the homepage that the partial is written to.
 *
 * Named for its route the way `partials/azera/bench-section` is, because the
 * include site — not this script — decides where a section goes.
 */
const CH_PARTIAL_FILE = 'views/partials/clarity/bench-section.clarity.html';

/**
 * The charts this section publishes, in reading order, and the words a reader
 * gets instead of the picture.
 *
 * TWO FIGURES, NOT THREE. `memory` was removed from the homepage on 2026-12-02,
 * and the reason is legibility rather than shame: the chart's x-axis is shared
 * by every engine, and one engine's retained/peak spread compresses every other
 * bar into the left third of the plot. On the published v0.7.0 run Latte's peak
 * sat at ~8.3 MB against a ~3 MB field, so six of seven rows were unreadable and
 * the two numbers a reader can act on — the heap retained after a run, and the
 * run's high-water mark — were visible only for Latte. A chart whose shape is
 * set by its outlier is not a comparison.
 *
 * The figure is still published: `veChartOrder()` draws it for the competition
 * site and for clarity-engine's docs, where it sits in a per-shape section with
 * its own table beside it and a reader can see the numbers the bar compresses.
 *
 * `title` is the tile's heading and `mode` its qualifier, both LIVE TEXT: the
 * chart itself is an <img>, so a reader using a screen reader who reaches the
 * surrounding markup never sees the chart's own title. `note` says what the
 * figure measures, in words that carry no figure — every number on this section
 * is either inside a chart or in the footnote, both of which are recomputed from
 * the dataset, while a number typed into a sentence is recomputed by nothing.
 *
 * `file` carries the page in its name (`homepage-mixed-…`) so a second page
 * cannot collide with this one, and so the sweep in the driver can be narrow.
 *
 * @return array<string,array{file:string,title:string,mode:string,note:string}>
 */
function chChartMeta(): array
{
    return [
        // Steady state — the headline. Drawn as a RANGE rather than a bar
        // because the two facts a reader needs together are how fast an engine
        // usually is (the dot) and how steady it is (the caps).
        'render-time' => [
            'file'  => 'homepage-%s-render-time.svg',
            'title' => 'Time per render',
            'mode'  => 'steady state',
            'note'  => 'Every render of the same page is measured: the dot is the median, the caps the '
                . 'fastest observation and the 95th percentile.',
        ],
        // The first request after a deploy. It is the one figure that separates
        // a compiling engine from an include, and Clarity's own claim — compile
        // once, then straight PHP — is only legible beside it.
        'warm-cost' => [
            'file'  => 'homepage-%s-warm-cost.svg',
            'title' => 'First render',
            'mode'  => 'cold template cache',
            'note'  => 'The first request after a deploy: engine classes load, the template compiles, the '
                . 'cache is written and the page renders once.',
        ],
    ];
}

/**
 * One published page: the tab label and the sentence that says what it renders.
 *
 * The `about` text is LIVE TEXT inside its panel, in the Azera section's slot,
 * and it must not state a figure for the same reason the tile notes must not:
 * a number typed into a sentence is recomputed by nothing.
 *
 * @return array<string,array{label:string,about:string}>
 */
function chPageMeta(): array
{
    return [
        'mixed' => [
            'label' => 'Mixed',
            'about' => 'The heavy page: a block of flat values each emitted twice — once as text, once '
                . 'in an attribute — and a table of rows with six fields each, every value HTML-special '
                . 'so the escaping path does real work in both contexts.',
        ],
        'entities' => [
            'label' => 'Objects',
            'about' => 'Two properties, a nested object, a nullable property behind a default, and an array '
                . 'inside an object — the shape most real templates are, and the only page where property '
                . 'access itself is on the clock.',
        ],
        'entities-array' => [
            'label' => 'Objects as arrays',
            'about' => 'The same content in the same order with the same values held as nested arrays and '
                . 'read by key instead of by property — so the difference from the tab beside it is the '
                . 'access shape and nothing else.',
        ],
        'sample' => [
            // `Nested loops`, not `Scalars` — see vePageMeta() in
            // view-engine-report.php for the full reason. The page's data is
            // scalars, but what its timing measures is structure: it is the only
            // shape whose iteration nests, so it emits the most markup and
            // renders slowest. The two tables must agree or the same shape is
            // published under two names.
            'label' => 'Nested loops',
            'about' => 'A loop over 200 items, each emitting a filtered label and a nested loop of ten spans: '
                . 'the only shape whose iteration nests, so the largest render here — and the slowest.',
        ],
    ];
}

/** A page's chart filename, from the page-independent template in chChartMeta(). */
function chChartFile(string $page, string $kind): string
{
    return sprintf(chChartMeta()[$kind]['file'], $page);
}

/**
 * The query string that makes a chart URL unique per VERSION of its content.
 *
 * Necessary because these SVGs are served by RoadRunner's `static` middleware
 * straight from `public/` — the PHP asset route, and any `Cache-Control` it sets,
 * is never reached. So the browser is free to reuse a previously fetched copy,
 * and after a re-run it did: the homepage kept showing the previous results.
 *
 * A content hash rather than a release number or a timestamp, for two reasons:
 *  - a TIMESTAMP changes on every render even when nothing moved, which throws
 *    away a cache that was still correct and makes the generated partial
 *    non-deterministic (the report's own rule: two renders of one dataset are
 *    byte-identical);
 *  - a RELEASE number has to be supplied and will be forgotten.
 * The hash moves exactly when the bytes move, so a re-run that changes a figure
 * busts the cache and a re-run that does not leaves it alone.
 *
 * Safe as a cache-buster: the query is ignored by the static handler, so the
 * same file is served under a new URL.
 */
function chChartVersion(string $svg): string
{
    return substr(hash('sha256', $svg), 0, 10);
}

/** The chart kinds in reading order. */
function chChartOrder(): array
{
    return array_keys(chChartMeta());
}

/**
 * The dataset a bare `php scripts/clarity-homepage-report.php` renders.
 *
 * The newest `view-engine-*.json` beside the harness, ignoring two kinds of
 * file that are real measurements but are not THE headline:
 *
 *  - `-local-` smoke runs. These are short local spot-checks
 *    (`--iterations-per-run=300`) that are not comparable with a full run, so
 *    picking one by mtime would publish a 300x budget on a page whose footnote
 *    says otherwise.
 *  - `-nojit` A/B arms. The JIT-off comparison is measured at full budget and is
 *    perfectly valid, which is exactly what makes it dangerous here: it is
 *    always newer than the headline run it was measured against, so an mtime
 *    sort would republish the page on the slower arm and the footnote would not
 *    change a word. The charts state the PHP build but not whether JIT was on
 *    (see `chCharts()`), so nothing downstream would catch it.
 *
 * A caller who wants either one says so with --dataset.
 *
 * Returns null when there is no dataset at all, so the driver can fail with the
 * paths it looked in rather than with a glob string.
 */
function chDefaultDataset(): ?string
{
    $candidates = glob(dirname(__DIR__) . '/benchmarks/view-engine/view-engine-*.json') ?: [];
    $candidates = array_values(array_filter(
        $candidates,
        static fn(string $path): bool => !str_contains(basename($path), '-local-')
            && !str_contains(basename($path), '-nojit')
    ));
    if ($candidates === []) {
        return null;
    }

    usort($candidates, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));

    return $candidates[0];
}

// -----------------------------------------------------------------------------
// Rendering
// -----------------------------------------------------------------------------

/** Escape text for HTML text and attribute contexts. */
function chEscape(string $text): string
{
    return str_replace(
        ['&', '<', '>', '"'],
        ['&amp;', '&lt;', '&gt;', '&quot;'],
        $text
    );
}

/**
 * "Seven engines", with the verb that agrees with it.
 *
 * Counted from the rows rather than typed, for the reason the report gives: the
 * entrant count is a property of the RUN, and a sentence reading "Six engines"
 * above seven rows is the drift this whole generator exists to prevent.
 */
function chEntrantPhrase(array $rows): string
{
    $count = count($rows);

    return veEntrantPhrase($rows) . ($count === 1 ? ' renders' : ' render');
}

/**
 * Draw every page's charts. TWO now, not three — see chChartMeta().
 *
 * Keyed by page first, then kind, because the same figures are drawn once per
 * rendering shape and a caller must not be able to pair one page's bars with
 * another page's numbers — the keys make that mismatch unrepresentable.
 *
 * The kind list comes from `chChartOrder()`, which is `array_keys(chChartMeta())`.
 * It is NOT written out again here: when `memory` was dropped from the homepage,
 * a second hardcoded list in this function kept drawing it, so the section
 * published two charts while the generator claimed two and produced a third.
 * One list, one authority.
 *
 * @param list<list<array<string,mixed>>> $rowsByPage page => rows, in CH_PAGES order
 * @return array<string,array<string,string>> page => kind => SVG
 */
function chCharts(array $env, array $rowsByPage): array
{
    $tmp = sys_get_temp_dir() . '/clarity-homepage-' . bin2hex(random_bytes(6));
    if (!mkdir($tmp, 0777, true) && !is_dir($tmp)) {
        throw new RuntimeException("cannot create scratch directory {$tmp}");
    }

    $draw = [
        'render-time' => static fn(array $rows, array $env, string $tmp, string $page): string
            => veRenderTimeChart($rows, $env, $tmp, $page),
        'warm-cost'   => static fn(array $rows, array $env, string $tmp, string $page): string
            => veWarmCostChart($rows, $env, $tmp, $page),
        'memory'      => static fn(array $rows, array $env, string $tmp, string $page): string
            => veMemoryChart($rows, $env, $tmp, $page),
    ];

    $out = [];
    try {
        foreach ($rowsByPage as $page => $rows) {
            foreach (chChartOrder() as $kind) {
                $key = $draw[$kind]($rows, $env, $tmp, $page);
                // An empty key means the function declined to draw — a dataset
                // that lacks the columns for that figure. The function still
                // writes (and returns) a key when SvgChart yields nothing, so
                // the CONTENT is what decides: a tile is omitted rather than
                // drawn from an empty figure.
                if ($key === '') {
                    continue;
                }
                $path = $tmp . '/' . $key . '.svg';
                if (!is_file($path)) {
                    continue;
                }
                $svg = (string) file_get_contents($path);
                if (trim($svg) !== '') {
                    $out[$page][$kind] = $svg;
                }
            }
        }
    } finally {
        foreach (glob($tmp . '/*.svg') ?: [] as $drawn) {
            @unlink($drawn);
        }
        @rmdir($tmp);
    }

    return $out;
}

/**
 * The alternative text of one chart, rebuilt from the facts it was drawn from.
 *
 * Generated rather than typed, and for a sharper reason than the prose: this is
 * the ONLY description of the figure a reader using a screen reader gets, so it
 * has to carry the same numbers the rows carry rather than a transcription that
 * outlives the run it describes.
 *
 * Each kind states the figures THAT chart draws, ordered the way the chart draws
 * them, so the sentence and the bars rank identically.
 *
 * @param list<array<string,mixed>> $rows
 */
function chAltText(string $kind, array $rows): string
{
    // Sorted on the FIGURE, not on the formatted string: "10.00 MB" sorts before
    // "9.00 MB" lexicographically, which would state a ranking the chart does not
    // draw the moment a figure reaches five digits.
    $sortKey = [];
    $values  = [];
    foreach ($rows as $row) {
        if (!isset($row['engine'])) {
            continue;
        }
        $label = veEngineLabel((string) $row['engine']);

        if ($kind === 'render-time') {
            $v = veNum($row, 'median_ms');
            if ($v !== null) {
                $values[$label]  = number_format($v, 3) . ' ms median';
                $sortKey[$label] = $v;
            }
        } elseif ($kind === 'warm-cost') {
            $v = veNum($row, 'first_render_ms');
            if ($v !== null) {
                $values[$label]  = number_format($v, 3) . ' ms';
                $sortKey[$label] = $v;
            }
        } elseif ($kind === 'memory') {
            $retained = veNum($row, 'retained_mem');
            $floor    = veNum($row, 'base_mem');
            $peak     = veNum($row, 'peak_mem');
            if ($retained === null || $floor === null || $peak === null) {
                continue;
            }
            $mb = static fn(float $bytes): string => number_format($bytes / 1048576, 2) . ' MB';
            $values[$label]  = $mb($retained) . ' retained, ' . $mb($floor) . ' floor, ' . $mb($peak) . ' peak';
            $sortKey[$label] = $retained;
        }
    }
    if ($values === []) {
        return '';
    }
    // The charts order their rows by their own figure, ascending — the memory
    // chart by the retained dot, the others by their single value — so the
    // sentence must too, or it states a different ranking than the picture.
    uksort($values, static function (string $a, string $b) use ($sortKey): int {
        $byValue = ($sortKey[$a] ?? INF) <=> ($sortKey[$b] ?? INF);

        return $byValue !== 0 ? $byValue : strcasecmp($a, $b);
    });

    $parts = [];
    foreach ($values as $label => $reading) {
        $parts[] = $label . ' ' . $reading;
    }

    $lead = match ($kind) {
        'render-time' => 'Render time for the same page, median of every render, fastest first',
        'warm-cost'   => 'First render in a fresh process with a cold template cache, fastest first',
        'memory'      => 'Heap after a whole run, lightest retained first',
        default       => 'Measured figures, lowest first',
    };

    return $lead . ': ' . implode(', ', $parts) . '.';
}

/**
 * The conditions line under the section: how the numbers were obtained.
 *
 * Every clause is read from the dataset's `env` block, so the caption cannot
 * describe a run other than the one behind it — the same rule the report's own
 * environment block follows. A clause whose field is missing is omitted rather
 * than guessed: an older dataset genuinely did not record it.
 */
function chConditions(array $env): string
{
    $budget = [];
    $iters  = $env['iterations_per_run'] ?? null;
    $runs   = $env['runs'] ?? null;
    if (is_numeric($iters) && is_numeric($runs)) {
        $budget[] = 'Median of ' . number_format((int) $iters) . ' renders per run over '
            . (int) $runs . ' runs';
    } elseif (is_numeric($iters)) {
        $budget[] = 'Median of ' . number_format((int) $iters) . ' renders per run';
    }
    if (is_numeric($env['items'] ?? null)) {
        $budget[] = (int) $env['items'] . ' items per render';
    }

    $sentence = $budget === [] ? 'Aggregated over multiple runs' : implode(', ', $budget);
    // In-process is not a detail here: these figures compare template engines,
    // not web servers, and a reader who compared them with the Azera section's
    // end-to-end HTTP numbers would otherwise be comparing two different things.
    $sentence .= ', rendered in-process on the PHP CLI.';

    $env_parts = [];
    if (is_string($env['php_version'] ?? null) && $env['php_version'] !== '') {
        $env_parts[] = 'PHP ' . $env['php_version'];
    }
    if (array_key_exists('opcache', $env)) {
        $env_parts[] = 'OPcache (opcache.enable_cli): ' . (($env['opcache'] ?? false) ? 'yes' : 'no');
    }
    // The JIT clause comes from the SHARED renderer, so this footnote and the
    // published report cannot word one run two ways. It is empty for a dataset
    // that did not record the JIT — "not recorded" is not "off", and inventing
    // either would misdescribe the run behind the numbers above.
    $jit = \AzeraCompetition\Report\Provenance::jitClause($env);
    if ($jit !== '') {
        $env_parts[] = $jit;
    }
    // The Clarity revalidate window, from the same shared renderer. It moves the
    // Clarity bar and cannot be seen from the other engines' rows, so it belongs
    // in the caption rather than only in the dataset.
    $reval = \AzeraCompetition\Report\Provenance::clarityRevalidateClause($env);
    if ($reval !== '') {
        $env_parts[] = $reval;
    }
    if ($env_parts !== []) {
        $sentence .= ' ' . implode(' · ', $env_parts) . '.';
    }

    return $sentence;
}

/**
 * The whole section as a Clarity partial.
 *
 * A progressive switch, exactly like the Azera section's: every page's charts
 * are rendered visible and in order, and bench-switch.ts is the only thing that
 * hides any of them. A reader without JS sees the three shapes stacked — the
 * layout this section had when it showed one page — rather than a dead strip.
 *
 * The strip is only emitted when there are at least two pages, because a
 * one-tab strip is decoration; and the selected tab is the FIRST ACCEPTED
 * panel, not the first page tried, since deciding it from the loop index marks
 * a tab selected that may already have been dropped.
 *
 * Each tile is a full-width row rather than a half-width pair, because the
 * range charts reserve a fixed name/value gutter that would set the text inside
 * a half-width figure smaller than the text around it.
 *
 * @param array<string,list<array<string,mixed>>> $rowsByPage page => rows, in CH_PAGES order
 * @param array<string,array<string,string>>      $charts     page => kind => SVG (see chCharts())
 */
function chSection(array $env, array $rowsByPage, string $chartUrl, array $charts): string
{
    $intro = chEntrantPhrase(reset($rowsByPage) ?: [])
        . ' the same pages from the same template and the same data. Each tab is a different RENDERING SHAPE'
        . ' — what a render actually costs depends on it, so the tabs answer "how does this engine behave on'
        . ' the page I am writing" rather than "who wins one synthetic page". Each engine renders in-process,'
        . ' so a difference here is the engine rather than the server, and inside every chart each row is'
        . ' relative to the fastest.';

    $meta = chPageMeta();
    $tabs = [];
    $panels = [];
    $selected = true;

    foreach ($charts as $page => $byKind) {
        if (!isset($meta[$page])) {
            continue;
        }
        // A page the dataset lacks a figure for is dropped whole: a tab whose
        // panel is one chart short still renders, but a tab whose panel is EMPTY
        // is a dead end, and bench-switch.ts refuses a mismatched strip anyway.
        $tiles = [];
        foreach (chChartOrder() as $kind) {
            if (!isset($byKind[$kind])) {
                continue;
            }
            $chartMeta = chChartMeta()[$kind];
            $alt = chAltText($kind, $rowsByPage[$page] ?? []);

            $tiles[] = sprintf(
                "            <div class=\"col-12 bench-tile\">\n"
                . "              <p class=\"bench-tile-title\">%s <span class=\"bench-tile-mode\">%s</span></p>\n"
                . "              <img src=\"%s/%s?v=%s\"\n"
                . "                class=\"img-fluid w-100\"\n"
                . "                alt=\"%s\"/>\n"
                . "              <p class=\"bench-tile-note\">%s</p>\n"
                . "            </div>",
                chEscape($chartMeta['title']),
                chEscape($chartMeta['mode']),
                chEscape(rtrim($chartUrl, '/')),
                chEscape(chChartFile($page, $kind)),
                chEscape(chChartVersion($byKind[$kind])),
                chEscape($alt),
                chEscape($chartMeta['note'])
            );
        }
        if ($tiles === []) {
            continue;
        }

        $panelId = 'bench-clarity-' . str_replace('_', '-', $page);

        $tabs[] = sprintf(
            "          <button type=\"button\" class=\"bench-tab\" role=\"tab\"\n"
            . "            id=\"%s-tab\" aria-controls=\"%s\"\n"
            . "            aria-selected=\"%s\">\n"
            . "            %s\n"
            . "          </button>",
            $panelId,
            $panelId,
            $selected ? 'true' : 'false',
            chEscape($meta[$page]['label'])
        );
        $selected = false;

        $panels[] = sprintf(
            "        <div class=\"bench-panel\" id=\"%s\" role=\"tabpanel\"\n"
            . "          aria-labelledby=\"%s-tab\">\n"
            . "          <p class=\"text-center text-muted small mb-3\">%s</p>\n"
            . "          <div class=\"row g-4 justify-content-center align-items-start\">\n"
            . "%s\n"
            . "          </div>\n"
            . "        </div>",
            $panelId,
            $panelId,
            chEscape($meta[$page]['about']),
            implode("\n", $tiles)
        );
    }

    if ($panels === []) {
        throw new RuntimeException(
            'the dataset produced no chart for any of ' . implode(', ', CH_PAGES)
            . '; nothing to write'
        );
    }

    $switcher = count($panels) > 1
        ? "      <div class=\"bench-switch\" role=\"tablist\" aria-label=\"Benchmark page\">\n"
            . implode("\n", $tabs) . "\n"
            . "      </div>\n"
        : '';

    return "{# Generated by azera-competition scripts/clarity-homepage-report.php. #}\n"
        . "{# Do not edit: the numbers and conditions come from the run. #}\n"
        . "      <p class=\"text-center text-muted mb-4 pb-2 mx-auto\" style=\"max-width: 760px;\">\n"
        . '        ' . chEscape($intro) . "\n"
        . "      </p>\n"
        . $switcher
        . "      <div class=\"bench-panels\" data-bench-panels>\n"
        . implode("\n", $panels) . "\n"
        . "      </div>\n"
        . "      <p class=\"text-center text-muted small mt-4 mb-0\">\n"
        . '        ' . chEscape(chConditions($env)) . "\n"
        . "      </p>\n";
}

// -----------------------------------------------------------------------------
// CLI
// -----------------------------------------------------------------------------
//
// Guarded so the pure helpers above can be REQUIRED by the test suite. Without
// the guard, including this file from a test would parse $argv, render a section
// and exit() the test process — which is not a test failure but a test run that
// silently stops. The script is still a plain `php scripts/x.php` for every
// normal caller: only a `require` from the tests takes the other branch.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__FILE__)) {
    return;
}

$opts = getopt('', ['dataset::', 'homepage::', 'chart-url::', 'out::', 'dry-run', 'help']);

if (isset($opts['help'])) {
    echo <<<TXT
azera-competition Clarity homepage benchmarks section

Options:
  --dataset=<path>   view-engine dataset to render (default: the newest
                     benchmarks/view-engine/view-engine-*.json, ignoring
                     the -local- smoke runs)
  --homepage=<dir>   The sailantis-homepage checkout to write into
                     (default: ../sailantis-homepage beside this repository)
  --chart-url=<url>  URL prefix the partial's <img> tags use
                     (default: /assets/images/clarity/benchmarks)
  --out=<dir>        Write the charts here instead of the homepage's asset tree
  --dry-run          Render and report, write nothing
  --help             Show this help

Writes:
  <homepage>/views/partials/clarity/bench-section.clarity.html
  <homepage>/public/assets/images/clarity/benchmarks/homepage-<page>-*.svg

Renders every page in CH_PAGES (Mixed, Objects, Scalars) as a switchable strip —
one rendering shape per tab. A page the dataset did not measure is dropped from
the strip rather than rendered as an empty tab.

TXT;
    exit(0);
}

$root     = dirname(__DIR__);
$home     = rtrim($opts['homepage'] ?? dirname($root) . '/sailantis-homepage', '/\\');
$chartUrl = rtrim($opts['chart-url'] ?? CH_CHART_URL, '/');
$dryRun   = isset($opts['dry-run']);

$dataset = $opts['dataset'] ?? chDefaultDataset();
if ($dataset === null || !is_file($dataset)) {
    fwrite(STDERR, "No dataset to render.\n");
    fwrite(STDERR, "Pass --dataset=<file>, or put a view-engine-*.json in "
        . $root . "/benchmarks/view-engine/.\n");
    exit(1);
}

[$env, $results] = veLoadDataset($dataset);

// Which of the section's pages this dataset actually measured.
//
// Fail loudly rather than render a subset: a tab drawn from a dataset that never
// measured its page would silently publish the wrong page's numbers. A page that
// is missing is DROPPED from the strip, so a dataset that predates one of these
// shapes still publishes the pages it does have (as its single-page self).
$present = vePages($results);
$rowsByPage = [];
foreach (CH_PAGES as $page) {
    if (!in_array($page, $present, true)) {
        continue;
    }
    $rows = veRowsForPage($results, $page);
    if (count($rows) >= 2) {
        $rowsByPage[$page] = $rows;
    }
}
if ($rowsByPage === []) {
    fwrite(STDERR, "Dataset {$dataset} measured none of " . implode(', ', CH_PAGES)
        . " with two or more engines.\n");
    fwrite(STDERR, "Pages present: " . implode(', ', $present) . "\n");
    exit(1);
}
if (count($rowsByPage) < count(CH_PAGES)) {
    fwrite(STDERR, 'Note: this dataset lacks ' . implode(', ', array_diff(CH_PAGES, array_keys($rowsByPage)))
        . "; the section will show " . implode(', ', array_keys($rowsByPage)) . ".\n");
}

$charts = chCharts($env, $rowsByPage);
$partial = chSection($env, $rowsByPage, $chartUrl, $charts);

// page => kind => filename, so the stale sweep and the writer agree on exactly
// the files this section owns.
$chartFiles = [];
foreach (array_keys($charts) as $page) {
    foreach (chChartOrder() as $kind) {
        if (isset($charts[$page][$kind])) {
            $chartFiles[$page][$kind] = chChartFile($page, $kind);
        }
    }
}

if ($dryRun) {
    echo "Dry run — nothing written.\n";
    echo "  dataset:  {$dataset}\n";
    echo "  homepage: {$home}\n";
    foreach ($rowsByPage as $page => $rows) {
        echo "  page:     {$page} (" . count($rows) . " engines)\n";
    }
    echo "  partial:  " . CH_PARTIAL_FILE . " (" . strlen($partial) . " bytes)\n";
    $total = 0;
    foreach ($chartFiles as $page => $byKind) {
        foreach ($byKind as $kind => $file) {
            echo "  chart:    {$file} (" . strlen($charts[$page][$kind]) . " bytes)\n";
            $total++;
        }
    }
    echo "  charts:   {$total} files\n";
    exit(0);
}

$partialPath = $home . '/' . CH_PARTIAL_FILE;
$chartsDir   = rtrim($opts['out'] ?? $home . '/public' . $chartUrl, '/\\');

foreach ([dirname($partialPath), $chartsDir] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create {$dir}\n");
        exit(1);
    }
}

// The chart directory persists between renders, so a chart this script has
// STOPPED drawing would keep sitting in the homepage's asset tree and keep being
// served — a figure no page embeds any more, still reachable by URL.
//
// The glob covers the whole `homepage-*` family, NOT just the pages in CH_PAGES.
// It used to iterate CH_PAGES, which swept the charts of every page still
// published and silently left behind the ones of a page that had just been
// REMOVED from the strip — exactly the case that matters. Dropping `sample` from
// the tabs on 2026-12-02 left three `homepage-sample-*` charts in `public/`,
// still served, referring to a page the section no longer showed.
//
// `homepage-` is this script's own namespace (see chChartMeta()), and the
// directory holds nothing else — a hand-drawn illustration or another section's
// charts live under a different prefix and are untouched.
foreach (glob($chartsDir . '/homepage-*.svg') ?: [] as $stale) {
    @unlink($stale);
}

$written = 0;
foreach ($chartFiles as $page => $byKind) {
    foreach ($byKind as $kind => $file) {
        file_put_contents($chartsDir . '/' . $file, $charts[$page][$kind]);
        $written++;
    }
}
file_put_contents($partialPath, $partial);

echo "Clarity homepage section\n";
echo "  dataset: {$dataset}\n";
echo "  pages:   " . implode(', ', array_keys($rowsByPage)) . "\n";
echo "  partial: {$partialPath}\n";
echo "  charts:  {$chartsDir} ({$written} files)\n";
