# Template engine benchmark

Seven engines render **the same pages** — a layout, an included partial, a loop over the items and nested loops inside it — so the numbers compare engines rather than templates. `Clarity` and `Native` are Azera engines; the others are the template languages Azera adapts.

**Environment** — PHP 8.5.11 · Linux 6.8.0-139-generic · SAPI cli · OPcache (`opcache.enable_cli`): yes · JIT: tracing (buffer 64M) · Clarity template revalidate: 60 s

**Budget** — 10,000 renders × 30 runs, 200 items per render

**Method** — Steady-state timings: the render loop for each (engine, page) cell runs in its own fresh process against a warm cache: one untimed warm-up render, then runs x iterations-per-run timed renders. No order: each (engine, page) cell is measured in its own process, so measurement order cannot affect a cell. The first render was measured as one render in a fresh process with a cold template cache: template compile, cache write and one render. Each engine’s own runtime classes are loaded BEFORE the clock starts, because that cost is once-per-process and page-independent.

**Engines** — Clarity dev-main (v0.8.0-rc.1) · NativeEngine (Azera) dev-main (v0.7.0-4-g888270c+dirty) · Plates 3.6.0 · Blade 12.69.2 · Twig 3.27.0 · Stempler 3.17.2 · Latte 3.1.6

_Measured 2026-12-05T15:41:05+00:00_

## Nested loops

The first rendering shape measured here: a layout, an included partial, a loop over 200 items that each emit a filtered label and a nested loop of ten spans — the only shape whose iteration nests, and so the largest render in the set. A time here and a time further down are not the same measurement — compare engines WITHIN a page.

## Time per render

![Render time per page](svg/view-engine/render-time.svg?v=4668a3540e)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

## First render

![First render](svg/view-engine/warm-cost.svg?v=938af623b4)

The first request after a deploy: the framework wires itself up, the template compiles, the cache is written, the page renders once. The engine's own runtime classes are loaded before the clock starts, because that cost is once per process and belongs to no page. Measured once per engine, each in its own fresh process; OPcache is on but its CLI segment is per-process, so the engine source is compiled there too. `native` has no compile step, so it leads; engines that compile pay this once per deploy only.

## Memory per run

![Memory per run](svg/view-engine/memory.svg?v=e40be21a87)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. One fresh process per engine, so no reading inherits another's footprint. Rows are sorted by the dot, lightest first.

Latte's right cap is higher because its `{block}`/layout rendering creates reference cycles (about 4 KB per render) that PHP releases in batches, so the peak records the moment just before a release — a bounded transient, not a leak. The retained dot is the like-for-like figure on every engine.

## Results

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 5.224 | 1.226 | 0.354 | 0.344 | 0.325 | 0.406 | 2.35 | 2.74 |
| Native | 1.458 | — | 0.408 | 0.396 | 0.373 | 0.470 | 1.61 | 2.15 |
| Stempler | 58.989 | 4.173 | 0.440 | 0.426 | 0.402 | 0.506 | 2.42 | 2.84 |
| Plates | 2.616 | — | 0.443 | 0.428 | 0.406 | 0.515 | 1.68 | 2.57 |
| Latte | 74.609 | 5.783 | 0.631 | 0.606 | 0.579 | 0.734 | 2.88 | 8.56 |
| Blade | 21.598 | 1.185 | 0.670 | 0.647 | 0.610 | 0.776 | 3.01 | 3.49 |
| Twig | 51.039 | 2.452 | 1.068 | 1.033 | 0.986 | 1.241 | 2.93 | 3.62 |

## Mixed — another rendering shape

Rendering the heavy page: 20 flat variables each read twice (as text and as a data-value attribute) plus 20 rows of six fields each, over 40 flat variable accesses per render and 1440 in total at 200 items, with every value HTML-special so the escape path does real work in both the body and an attribute context. A time here and a time above are not the same measurement — compare engines WITHIN a page rather than across pages.

### Time per render — Mixed

![Time per render — Mixed](svg/view-engine/mixed-render-time.svg?v=a4b14783ea)

### First render (fresh process, cold template cache) — Mixed

![First render (fresh process, cold template cache) — Mixed](svg/view-engine/mixed-warm-cost.svg?v=26eaacddb3)

### Memory per run — Mixed

![Memory per run — Mixed](svg/view-engine/mixed-memory.svg?v=9e747d8329)

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 25.539 | 1.644 | 0.278 | 0.270 | 0.256 | 0.322 | 2.48 | 3.56 |
| Native | 1.798 | — | 0.316 | 0.307 | 0.289 | 0.362 | 1.73 | 2.79 |
| Stempler | 84.451 | 9.668 | 0.337 | 0.326 | 0.309 | 0.389 | 2.59 | 3.26 |
| Plates | 3.780 | — | 0.352 | 0.341 | 0.320 | 0.405 | 1.80 | 2.65 |
| Latte | 106.018 | 11.290 | 0.463 | 0.445 | 0.419 | 0.539 | 3.02 | 11.15 |
| Blade | 23.055 | 1.032 | 0.568 | 0.555 | 0.513 | 0.658 | 3.13 | 3.44 |
| Twig | 78.290 | 3.795 | 0.636 | 0.615 | 0.582 | 0.734 | 3.09 | 4.68 |

## Objects — another rendering shape

Rendering two properties, a nested object, a nullable property behind a default, and an array inside an object. A time here and a time above are not the same measurement — compare engines WITHIN a page rather than across pages.

### Time per render — Objects

![Time per render — Objects](svg/view-engine/entities-render-time.svg?v=1c3cee85e6)

### First render (fresh process, cold template cache) — Objects

![First render (fresh process, cold template cache) — Objects](svg/view-engine/entities-warm-cost.svg?v=da9cb7b7b8)

### Memory per run — Objects

![Memory per run — Objects](svg/view-engine/entities-memory.svg?v=73d65e9ae1)

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 6.049 | 0.956 | 0.083 | 0.079 | 0.076 | 0.103 | 2.37 | 2.76 |
| Native | 1.251 | — | 0.105 | 0.100 | 0.096 | 0.128 | 1.64 | 2.15 |
| Plates | 3.020 | — | 0.115 | 0.109 | 0.105 | 0.139 | 1.70 | 2.15 |
| Stempler | 64.622 | 4.252 | 0.121 | 0.115 | 0.110 | 0.144 | 2.46 | 2.88 |
| Latte | 85.105 | 5.807 | 0.250 | 0.238 | 0.226 | 0.301 | 2.91 | 8.33 |
| Blade | 22.041 | 0.602 | 0.267 | 0.258 | 0.242 | 0.317 | 3.03 | 3.43 |
| Twig | 61.612 | 2.096 | 0.418 | 0.402 | 0.379 | 0.493 | 2.99 | 3.60 |

## Objects as arrays — another rendering shape

Rendering the same content in the same order with the same values held as nested arrays, so access shape is the only difference. A time here and a time above are not the same measurement — compare engines WITHIN a page rather than across pages.

### Time per render — Objects as arrays

![Time per render — Objects as arrays](svg/view-engine/entities-array-render-time.svg?v=9fb5a94883)

### First render (fresh process, cold template cache) — Objects as arrays

![First render (fresh process, cold template cache) — Objects as arrays](svg/view-engine/entities-array-warm-cost.svg?v=8f266abd8c)

### Memory per run — Objects as arrays

![Memory per run — Objects as arrays](svg/view-engine/entities-array-memory.svg?v=b334aae0cf)

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 5.967 | 0.936 | 0.086 | 0.081 | 0.079 | 0.108 | 2.43 | 3.16 |
| Native | 1.274 | — | 0.107 | 0.102 | 0.097 | 0.129 | 1.69 | 2.15 |
| Plates | 2.713 | — | 0.115 | 0.109 | 0.104 | 0.141 | 1.76 | 2.15 |
| Stempler | 63.032 | 4.289 | 0.124 | 0.119 | 0.112 | 0.149 | 2.51 | 2.93 |
| Latte | 85.114 | 5.799 | 0.253 | 0.241 | 0.227 | 0.303 | 2.97 | 8.40 |
| Blade | 20.727 | 0.599 | 0.271 | 0.261 | 0.243 | 0.325 | 3.09 | 3.48 |
| Twig | 61.626 | 2.029 | 0.357 | 0.346 | 0.326 | 0.417 | 3.04 | 3.66 |

- **First render** — the first request after a deploy, in a fresh process per engine: boot, framework wiring, compile, cache write, one render. The template cache is cold.
- **Mean / Median / Min / p95** — over every individual render across all runs.
- **Retained** — heap still held after a whole run, after a gc pass, in a fresh process.
- **Peak** — the same run's high-water mark, where the first compile's transient allocation lives. Not a second measurement of Retained.

---

> **Auto-generated.** Reproduce with:
> `php -d opcache.enable_cli=1 benchmarks/view-engine/run.php --engines=native,clarity,plates,blade,twig,stempler,latte --iterations-per-run=10000 --runs=30 --items=200 --out=results/<date>`
> then `php scripts/view-engine-report.php --dataset=benchmarks/view-engine/results-<date>.json`. Do not edit by hand — re-run the harness to update it.

Every chart is a plain SVG generated from the result JSON, so the numbers and the diagrams can never disagree.
