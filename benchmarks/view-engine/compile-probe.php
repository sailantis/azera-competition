<?php

declare(strict_types=1);

/**
 * ONE engine's TEMPLATE COMPILE cost, separated from process and JIT start-up.
 *
 * Prints milliseconds on stdout, or nothing and a non-zero status.
 *
 * WHY A SECOND COLUMN EXISTS AT ALL
 *
 * `first-render-probe.php` times one render in a fresh process, which is the
 * honest "first request after a deploy" figure: compile + cache write + one
 * render, with the engine's own class loading hoisted out. That number is real
 * and worth publishing, but it is NOT a measure of how fast an engine compiles,
 * because a cold process is dominated by costs that have nothing to do with
 * compilation and that are specific to each engine's framework:
 *
 *   engine    cold first render   true compile   inflation
 *   native                 1.78         0.41        4.3x
 *   plates                 3.79         0.54        7.0x
 *   blade                  22.2         1.09       20.4x
 *   clarity                26.0         1.88       13.8x
 *   twig                   82.3         3.82       21.5x
 *   stempler               90.4         9.27        9.8x
 *   latte                 112.0        12.47        9.0x
 *
 * Every engine is inflated, by a factor that differs per engine, so the cold
 * column RANKS ENGINES BY HOW MUCH START-UP THEIR FRAMEWORK HIDES rather than by
 * how fast they compile. Both columns are published for that reason: the cold
 * one answers "what does the first request cost", this one answers "what does a
 * compile cost", and they are different questions.
 *
 * HOW THE COMPILE IS ISOLATED
 *
 *   1. A WARM-UP RENDER, untimed. It pays class loading, engine boot, the first
 *      compile and the one-shot JIT trace formation. None of that is compile
 *      work, and all of it is once-per-process.
 *   2. N TIMED COMPILES OF BYTE-IDENTICAL CONTENT AT DIFFERENT PATHS.
 *
 * Step 2 is the part that has to be got right, and every simpler version of it
 * is wrong in a way that produces a plausible number:
 *
 *   - Re-rendering the same view after flushCache() does NOT compile. Deleting
 *     cache FILES cannot un-declare a cache CLASS, so an engine that guards on
 *     `class_exists()` skips the work and reports a warm render. That is the
 *     defect first-render-probe.php was written to escape; it reappears the
 *     moment you try to get a "second compile" the easy way.
 *   - Editing the template does not reliably recompile either. Clarity keys
 *     freshness on the source MTIME, which has one-second resolution, so two
 *     edits in the same second are invisible; and a marker appended OUTSIDE the
 *     content block of a child template is discarded by inheritance and never
 *     reaches the compiled output at all.
 *
 * A copy of the template tree at a different PATH is immune to all of that. The
 * content is byte-identical, so the work is identical; the cache key differs, so
 * nothing can be skipped. The probe asserts both: every timed compile must
 * WRITE A NEW CACHE FILE and the rendered output must be byte-identical to the
 * warm-up render. If either check fails the reading is suppressed rather than
 * published.
 *
 * WHY JIT IS DISABLED FOR THIS COLUMN
 *
 * On PHP 8.5 with `opcache.jit=tracing` a tracing JIT is forming traces for the
 * COMPILER's own code while the compiler runs, and every compile emits a class
 * under a new name, so every iteration is a fresh trace target. Measured over
 * nine successive compiles of identical content on the bench VM, Clarity swung
 * 3.2-18.7 ms with the JIT on (10-49 KB of trace buffer consumed per compile) and
 * sat flat at 1.6-2.0 ms with it off.
 *
 * That noise is not a Clarity property, it is a PHP property that only Clarity
 * TRIGGERS: a tracing JIT compiles code that runs hot, and Clarity's compiler is
 * the only entrant that executes enough of its own PHP to cross the threshold.
 * Blade, Twig, Latte and Plates are unaffected because `compileString()` is a
 * regex pass that never gets hot. Leaving the JIT on would therefore compare
 * "Clarity compiling plus warming a JIT" against "everyone else compiling", which
 * is not a comparison of compilers.
 *
 * The JIT is unaffected for every other column: `run.php` still spawns the
 * steady-state, memory and first-render probes with the configured JIT. Only this
 * probe, which measures COMPILATION, turns it off.
 *
 * ENGINES THAT HAVE NO COMPILE STEP
 *
 * `native` renders raw PHP and `plates` processes its template on EVERY render —
 * `setCachePath()` throws `LogicException: Caching is not supported by this
 * ViewEngine` because there is no cache to point at. For those two a one-time
 * compile cost does not exist, so the column is not zero and not missing: it is
 * not applicable. They exit with status 3, which the harness records as
 * "no compile step" and renders as such, rather than a 0 that would read as
 * instantaneous compilation.
 *
 * Exit status:
 *   0  reading on stdout
 *   1  unusable argument, or the engine skipped the work (the assertion failed)
 *   3  the engine has no template cache, so it has no compile step to measure
 *
 * Usage:
 *   php compile-probe.php <engine> <page> [items] [private-cache-dir] [samples]
 *
 * Prints "<median_ms> <min_ms> <output_bytes> <samples>".
 */

require_once __DIR__ . '/engines.php';

$engineKey = (string) ($argv[1] ?? '');
$pageKey   = (string) ($argv[2] ?? 'sample');
$items     = (int) ($argv[3] ?? 200);
$cacheDir  = (string) ($argv[4] ?? '');
$samples   = (int) ($argv[5] ?? 5);

$viewPath = __DIR__ . '/templates';

// The page table is SHARED with the harness rather than duplicated, so the
// compile column can never describe a page the run did not choose.
$pages = require __DIR__ . '/pages.php';

if (!isset($pages[$pageKey]) || $samples < 1) {
    exit(1);
}

$template = $pages[$pageKey]['template'];
$vars     = $pages[$pageKey]['vars']($items);

/**
 * Recursive copy. The variant trees must contain the layouts and partials too,
 * or an `{% extends %}` in the copy would resolve against the ORIGINAL tree and
 * the compile would be measured against the wrong files.
 */
$copyTree = static function (string $from, string $to) use (&$copyTree): void {
    if (!is_dir($to) && !@mkdir($to, 0777, true) && !is_dir($to)) {
        throw new RuntimeException("cannot create {$to}");
    }

    $entries = @scandir($from);
    if ($entries === false) {
        throw new RuntimeException("cannot read {$from}");
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $src = $from . '/' . $entry;
        $dst = $to . '/' . $entry;

        if (is_dir($src)) {
            $copyTree($src, $dst);
        } elseif (!@copy($src, $dst)) {
            throw new RuntimeException("cannot copy {$src}");
        }
    }
};

$removeTree = static function (string $dir) use (&$removeTree): void {
    if (!is_dir($dir)) {
        return;
    }

    $entries = @scandir($dir);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir . '/' . $entry;

        if (is_dir($path) && !is_link($path)) {
            $removeTree($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
};

try {
    ['engine' => $view] = benchmarkEngine($engineKey, $template, false);
} catch (InvalidArgumentException) {
    exit(1);
}

// A PRIVATE base directory. The harness deletes it afterwards; the probe also
// removes any stale copy from a recycled PID before it starts.
$base = ($cacheDir !== '' ? $cacheDir : sys_get_temp_dir() . '/ve-compile-' . getmypid()) . '/tmp';
$removeTree($base);

try {
    $copyTree($viewPath, $base . '/root');

    $view->setViewPath($base . '/root');

    // Latte resolves through ONE loader directory and refuses a namespace that
    // falls outside it (LatteAdapter::toRelative), so its variants have to live
    // UNDER the view path. Every other engine takes sibling namespaces.
    $latte       = str_starts_with($engineKey, 'latte');
    $names       = [];
    $variantDirs = [];

    for ($i = 0; $i <= $samples; $i++) {
        if ($latte) {
            $dir             = $base . '/root/v' . $i;
            $variantDirs[$i] = $dir;
            $copyTree($viewPath, $dir);
            $names[$i] = 'v' . $i . '/' . $pageKey;
        } else {
            $dir             = $base . '/tpl' . $i;
            $variantDirs[$i] = $dir;
            $copyTree($viewPath, $dir);
            $view->addNamespace('ve' . $i, $dir);
            $names[$i] = 've' . $i . '::' . $pageKey;
        }
    }

    $cachePath = ($cacheDir !== '' ? $cacheDir : $base) . '/cache';
    $hasCache  = false;

    if (method_exists($view, 'setCachePath')) {
        try {
            $view->setCachePath($cachePath);
            $view->getCachePath();
            $hasCache = true;
        } catch (LogicException) {
            // `native` and `plates` have no template cache: they process the
            // template on every serve, so there is no one-time compile to time.
            $hasCache = false;
        }
    }

    if (!$hasCache) {
        exit(3);
    }

    // Load the engine's runtime classes, then pay every remaining one-shot cost
    // in ONE untimed render. The timed compiles below repeat only the compile.
    preloadEngineRuntime($engineKey, $view);

    $warm = $view->render($names[0], $vars);
    $warmLen = strlen($warm);

    clearstatcache();

    $countFiles = static function () use ($cachePath): int {
        if (!is_dir($cachePath)) {
            return 0;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cachePath, FilesystemIterator::SKIP_DOTS)
        );

        $n = 0;
        foreach ($it as $file) {
            if ($file->isFile()) {
                $n++;
            }
        }

        return $n;
    };

    $timings = [];
    $bytes   = 0;

    for ($i = 1; $i <= $samples; $i++) {
        $before = $countFiles();

        $start  = hrtime(true);
        $output = $view->render($names[$i], $vars);
        $timings[] = (hrtime(true) - $start) / 1e6;

        clearstatcache();
        $after = $countFiles();

        // The two assertions that make this column trustworthy. If either fails
        // the engine skipped the work, and a fast-looking number would be a lie.
        if ($after <= $before) {
            exit(1);
        }

        if (strlen($output) !== $warmLen || $output !== $warm) {
            exit(1);
        }

        $bytes = strlen($output);
    }

    sort($timings);

    printf(
        "%.4f %.4f %d %d\n",
        $timings[intdiv(count($timings), 2)],
        $timings[0],
        $bytes,
        count($timings)
    );
} catch (Throwable) {
    exit(1);
} finally {
    $removeTree($base);
}
