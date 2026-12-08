<?php

declare(strict_types=1);

/**
 * The engines the view-engine benchmark measures, built in ONE place.
 *
 * WHY THIS IS SHARED AND NOT INLINED IN EACH CONSUMER
 *
 * Three files build engines: the harness (run.php), the memory probe
 * (peak-probe.php) and the first-render probe (first-render-probe.php). Before
 * this file, each held its own `switch ($key)`, and they drifted in exactly the
 * way that matters: a probe that does not know about an engine key either dies
 * (visible) or measures a DIFFERENT engine and prints it under that key's row
 * (invisible, and plausible). `clarity-open` was the live example — the harness
 * learned the mode and the probe had to be taught it separately, with a test
 * asserting the probe applies it.
 *
 * The cost of one shared definition is that the three consumers cannot diverge;
 * the cost of three private ones is a wrong number that looks right.
 *
 * WHAT THIS FUNCTION DOES NOT DO
 *
 * It does not configure the view path, the namespace or the cache location.
 * Those depend on the caller (the memory probe passes a private cache directory
 * per render count and page; the harness uses each engine's default), so they
 * stay with the caller. What is fixed here is only the engine's IDENTITY — the
 * class, the template extension, and any mode flag that changes the compiled
 * output.
 *
 * @return array{engine:object,penalty:?callable}
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Azera\Core\Engines\Adapters\BladeAdapter;
use Azera\Core\Engines\Adapters\LatteAdapter;
use Azera\Core\Engines\Adapters\PlatesAdapter;
use Azera\Core\Engines\Adapters\StemplerAdapter;
use Azera\Core\Engines\Adapters\TwigAdapter;
use Azera\Core\Engines\ClarityEngine;
use Azera\Core\Engines\NativeEngine;
use Clarity\Engine\Policy as ClarityPolicy;

/**
 * How long a Clarity template-freshness verdict is reused, in seconds.
 *
 * WHY THIS IS PART OF THE ENGINE'S IDENTITY AND NOT A KNOB LEFT ALONE
 *
 * `Clarity\Engine\Cache::isFresh()` stats every template dependency on every
 * render at the default `revalidateFreq = 0`. The three engines it is measured
 * against all memoize that check PER PROCESS instead:
 *
 * | engine  | per-process memo                                    |
 * | ------- | --------------------------------------------------- |
 * | Twig    | `Environment::$loadedTemplates` — `loadTemplate()` returns the instance before the freshness branch |
 * | Latte   | `Engine::loadTemplate()` short-circuits on `class_exists()` |
 * | Blade   | `CompilerEngine::$compiledOrNotExpired` |
 *
 * So a Clarity figure taken at the default charged it a per-render stat cost
 * none of Twig, Latte or Blade pays — the measurement flattered its competitors,
 * not itself. Stempler is the one engine that does stat per render
 * (`StemplerCache::isFresh()` on every `compile()`), and it still does.
 *
 * 60 is the value a long-lived production worker is expected to run with (it is
 * the template analogue of `opcache.revalidate_freq`, and it is what
 * sailantis-homepage and azera-competition set), so this also measures the
 * configuration the figure is supposed to describe. It comfortably covers a
 * timed loop, which takes seconds.
 */
const BENCHMARK_CLARITY_REVALIDATE_FREQ = 60;

/**
 * Build one engine by key.
 *
 * `$template` is the template NAME for this job and is used only for the
 * penalty closure. `$withPenalty` is false for the probes, which measure memory
 * and compile cost and have no use for a conversion that is subtracted from a
 * render time they do not record.
 *
 * The penalty is the template-name conversion Clarity itself performs
 * (`benchmarks::sample` -> `@benchmarks/sample.twig`). It exists so every engine
 * pays the same lookup before its render; charging it only to Clarity would
 * flatter Clarity. It is returned rather than baked in because the harness times
 * it separately (`--penalty-separate`) and the probes do not want it.
 *
 * @throws InvalidArgumentException for an unknown key, so a typo is a hard error
 *                                  rather than a silently different engine.
 */
function benchmarkEngine(string $key, string $template, bool $withPenalty = true): array
{
    $key = trim($key);

    $penaltyToTwig = static fn(): string => viewNameToTwig($template, '.twig');
    $penalty       = $withPenalty ? $penaltyToTwig : null;

    switch ($key) {
        case 'clarity':
            $engine = (new ClarityEngine())
                ->setExtension('.clarity.html')
                ->setRevalidateFreq(BENCHMARK_CLARITY_REVALIDATE_FREQ);
            break;

        case 'clarity-open':
            // Identical to the `clarity` arm in every respect but the policy, so
            // the compiled body differs ONLY in the policy-dependent parts (an
            // unrestricted policy grants `phpVariables`, which seeds the render
            // scope with extract() and reads PHP locals instead of
            // `$__c_va['name']` on every access — verified by diffing both modes'
            // generated class).
            //
            // Its compiled templates go to a SEPARATE cache directory. The cache
            // file is named after the template alone, so two policy engines
            // rendering the same page would otherwise overwrite each other's
            // class and each would invalidate and recompile on every visit — a
            // class that is policy-specific by design being rebuilt twice per run.
            // Only this arm is redirected; `clarity` keeps the default location
            // its published figures were measured with.
            $engine = (new ClarityEngine())
                ->setExtension('.clarity.html')
                ->setPolicy(ClarityPolicy::unrestricted())
                ->setRevalidateFreq(BENCHMARK_CLARITY_REVALIDATE_FREQ)
                ->setCachePath(sys_get_temp_dir() . '/clarity-bench-open');
            break;

        case 'native':
            $engine = (new NativeEngine())->setExtension('.native.php');
            break;

        case 'twig':
            $engine = new TwigAdapter();
            break;

        case 'plates':
            $engine = new PlatesAdapter();
            break;

        case 'blade':
            $engine = new BladeAdapter();
            break;

        case 'stempler':
            $engine = new StemplerAdapter();
            break;

        case 'latte':
            $engine = new LatteAdapter();
            break;

        default:
            throw new InvalidArgumentException("Unknown engine: {$key}");
    }

    return ['engine' => $engine, 'penalty' => $penalty];
}

/**
 * Azera's view-name syntax translated to Twig's.
 *
 * Lives here rather than in run.php so `benchmarkEngine()` can build the
 * penalty closure above. `run.php` still *calls* it through that closure; the
 * function itself is shared with the harness the same way `pages.php` is.
 *
 * Azera resolves `namespace::view.name` (Twig's separator for the same idea);
 * Twig wants `@namespace/view/name.twig`.
 */
function viewNameToTwig(string $view, string $extension): string
{
    $sep = strpos($view, '::');
    if ($sep !== false) {
        $ns       = substr($view, 0, $sep);
        $name     = substr($view, $sep + 2);
        $relative = str_replace(['.', '\\'], '/', $name);
        $suffix   = str_ends_with($relative, $extension) ? '' : $extension;

        return '@' . $ns . '/' . $relative . $suffix;
    }
    $relative = str_replace(['.', '\\'], '/', ltrim($view, '/'));
    $suffix   = str_ends_with($relative, $extension) ? '' : $extension;

    return $relative . $suffix;
}

/**
 * Load one engine's own runtime classes WITHOUT doing any template work.
 *
 * WHY THIS EXISTS
 *
 * `first_render_ms` times one render in a fresh process, and a compiled engine's
 * first render pays two different costs that have nothing to do with each other:
 *
 *   1. loading the engine's own class graph (its compiler, its traits, its
 *      lexer/parser), which happens ONCE per process no matter which template
 *      is rendered; and
 *   2. compiling THIS template, which is what the column is meant to compare.
 *
 * Cost 1 is not attributable to a page. Whichever (engine, page) cell is measured
 * first in a process pays it in full; every later cell in that same process does
 * not. Measured on the bench VM, Clarity's class graph is ~26 ms:
 *
 *   Compiler class load   9.1 ms  (the Compiler facade)
 *   new Compiler()       16.7 ms  (its traits, loaded lazily here)
 *   new Compiler() #2     0.00 ms
 *
 * and rendering the `mixed` page cost 50 ms cold but 11 ms once that was paid,
 * while `entities` cost 11 ms either way. So the published `mixed` figure was
 * ~39 ms of class loading wearing a compile's label — the same class of defect
 * this probe's own header records twice (Stempler's cache map, and Twig's and
 * Stempler's `class_exists()` skipping their compiles).
 *
 * So the probe calls this BEFORE it starts the clock. What remains in
 * `first_render_ms` is the template compile, the cache write and one render —
 * cost 2, which is what the column claims to measure.
 *
 * WHAT THIS MUST NOT DO
 *
 * Touch the cache, compile anything, or know the template. Each case is the
 * engine's OWN cheapest "load my runtime" action; anything more would move real
 * compile work out of the measured region and make the engine look faster than
 * it is. `native` is deliberately absent: a plain PHP include has no runtime to
 * load, and its "compile" is a render, so preloading nothing is the honest
 * answer rather than a gap.
 *
 * Returns false only for an unknown key; `benchmarkEngine()` has already rejected
 * those, and an unavailable driver is not an error — it means the engine builds
 * its runtime lazily on first render and there is nothing to pay up front.
 *
 * @throws InvalidArgumentException for an unknown key, like benchmarkEngine()
 */
function preloadEngineRuntime(string $key, object $engine): bool
{
    switch (trim($key)) {
        case 'clarity':
        case 'clarity-open':
            // Constructing the compiler loads the class, and on first call its
            // traits. It renders nothing, accepts no template name and touches no
            // cache, so nothing measurable moves out of the timed region.
            new \Clarity\Engine\Compiler();

            return true;

        case 'twig':
        case 'blade':
        case 'latte':
        case 'plates':
            // getDriver() forces the engine's own lazy initialisation: Twig's
            // Environment, Blade's Compiler factory, Latte's Engine, Plates'
            // Engine. It compiles no template and accepts no template name.
            if (method_exists($engine, 'getDriver')) {
                $engine->getDriver();
            }

            return true;

        case 'stempler':
            // StemplerEngine is `final` and the adapter exposes no driver getter,
            // so the class graph is loaded by naming it. Its own builder is
            // constructed on first render, which is template work, not runtime
            // loading, so it correctly stays inside the measured region.
            class_exists(\Spiral\Stempler\StemplerEngine::class);

            return true;

        case 'native':
            return true;

        default:
            throw new InvalidArgumentException("Unknown engine: {$key}");
    }
}