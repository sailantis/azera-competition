# Template engine benchmark

Seven engines render **the same pages** — a layout, an included partial, a loop over the items and nested loops inside it — so the numbers compare engines rather than templates. `Clarity` and `Native` are Azera engines; the others are the template languages Azera adapts.

**Environment** — PHP 8.5.11 · Linux 6.8.0-139-generic · SAPI cli · OPcache (`opcache.enable_cli`): yes · JIT: tracing (buffer 64M) · Clarity template revalidate: 60 s

**Budget** — 10,000 renders × 30 runs, 200 items per render

**Method** — Steady-state timings: the render loop for each (engine, page) cell runs in its own fresh process against a warm cache: one untimed warm-up render, then runs x iterations-per-run timed renders. No order: each (engine, page) cell is measured in its own process, so measurement order cannot affect a cell. The first render was measured as one render in a fresh process with a cold template cache: engine class loading, template compile, cache write and one render.

**Engines** — Clarity dev-main (v0.7.0-1-g95e2339) · NativeEngine (Azera) dev-main (v0.7.0-3-gcd7a45d) · Plates 3.6.0 · Blade 12.69.2 · Twig 3.27.0 · Stempler 3.17.2 · Latte 3.1.6

_Measured 2026-12-02T17:33:17+00:00_

## Nested loops

The first rendering shape measured here: a layout, an included partial, a loop over 200 items that each emit a filtered label and a nested loop of ten spans — the only shape whose iteration nests, and so the largest render in the set. A time here and a time further down are not the same measurement — compare engines WITHIN a page.

## Time per render

![Render time per page](svg/view-engine/render-time.svg)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

## First render

![First render](svg/view-engine/warm-cost.svg)

The first request after a deploy: engine classes load, the template compiles, the cache is written, the page renders once. Measured once per engine, each in its own fresh process; OPcache is on but its CLI segment is per-process, so the engine source is compiled there too. `native` has no compile step, so it leads; engines that compile pay this once per deploy only.

## Memory per run

![Memory per run](svg/view-engine/memory.svg)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. One fresh process per engine, so no reading inherits another's footprint. Rows are sorted by the dot, lightest first.

Latte's right cap is higher because its `{block}`/layout rendering creates reference cycles (about 4 KB per render) that PHP releases in batches, so the peak records the moment just before a release — a bounded transient, not a leak. The retained dot is the like-for-like figure on every engine.

## Results

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 30.039 | 0.357 | 0.346 | 0.324 | 0.413 | 2.35 | 2.76 |
| Native | 1.446 | 0.408 | 0.396 | 0.373 | 0.468 | 1.61 | 2.15 |
| Plates | 3.636 | 0.439 | 0.423 | 0.400 | 0.511 | 1.68 | 2.56 |
| Stempler | 59.878 | 0.439 | 0.425 | 0.400 | 0.504 | 2.42 | 2.84 |
| Latte | 86.589 | 0.629 | 0.605 | 0.577 | 0.725 | 2.88 | 8.56 |
| Blade | 39.208 | 0.672 | 0.648 | 0.611 | 0.777 | 3.01 | 3.49 |
| Twig | 61.666 | 1.074 | 1.039 | 0.988 | 1.248 | 2.93 | 3.62 |

## Mixed — another rendering shape

Rendering the heavy page: 20 flat variables each read twice (as text and as a data-value attribute) plus 20 rows of six fields each, over 40 flat variable accesses per render and 1440 in total at 200 items, with every value HTML-special so the escape path does real work in both the body and an attribute context. A time here and a time above are not the same measurement — compare engines WITHIN a page rather than across pages.

### Time per render — Mixed

![Time per render — Mixed](svg/view-engine/mixed-render-time.svg)

### First render (fresh process, cold template cache) — Mixed

![First render (fresh process, cold template cache) — Mixed](svg/view-engine/mixed-warm-cost.svg)

### Memory per run — Mixed

![Memory per run — Mixed](svg/view-engine/mixed-memory.svg)

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 45.687 | 0.280 | 0.271 | 0.255 | 0.329 | 2.48 | 3.56 |
| Native | 1.724 | 0.315 | 0.306 | 0.290 | 0.363 | 1.73 | 2.79 |
| Stempler | 80.991 | 0.334 | 0.324 | 0.309 | 0.381 | 2.59 | 3.26 |
| Plates | 5.160 | 0.354 | 0.343 | 0.318 | 0.409 | 1.80 | 2.65 |
| Latte | 114.322 | 0.456 | 0.440 | 0.416 | 0.521 | 3.02 | 11.15 |
| Blade | 41.218 | 0.569 | 0.557 | 0.514 | 0.651 | 3.13 | 3.46 |
| Twig | 93.340 | 0.635 | 0.614 | 0.583 | 0.732 | 3.09 | 4.75 |

## Objects — another rendering shape

Rendering two properties, a nested object, a nullable property behind a default, and an array inside an object. A time here and a time above are not the same measurement — compare engines WITHIN a page rather than across pages.

### Time per render — Objects

![Time per render — Objects](svg/view-engine/entities-render-time.svg)

### First render (fresh process, cold template cache) — Objects

![First render (fresh process, cold template cache) — Objects](svg/view-engine/entities-warm-cost.svg)

### Memory per run — Objects

![Memory per run — Objects](svg/view-engine/entities-memory.svg)

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 30.155 | 0.084 | 0.080 | 0.077 | 0.106 | 2.37 | 2.78 |
| Native | 1.252 | 0.106 | 0.100 | 0.096 | 0.129 | 1.64 | 2.15 |
| Plates | 3.763 | 0.116 | 0.109 | 0.105 | 0.143 | 1.70 | 2.15 |
| Stempler | 66.368 | 0.121 | 0.115 | 0.110 | 0.146 | 2.46 | 2.88 |
| Latte | 94.079 | 0.247 | 0.237 | 0.225 | 0.289 | 2.91 | 8.33 |
| Blade | 37.986 | 0.268 | 0.258 | 0.242 | 0.319 | 3.03 | 3.34 |
| Twig | 63.930 | 0.420 | 0.405 | 0.381 | 0.495 | 2.99 | 3.26 |

## Objects as arrays — another rendering shape

Rendering the same content in the same order with the same values held as nested arrays, so access shape is the only difference. A time here and a time above are not the same measurement — compare engines WITHIN a page rather than across pages.

### Time per render — Objects as arrays

![Time per render — Objects as arrays](svg/view-engine/entities-array-render-time.svg)

### First render (fresh process, cold template cache) — Objects as arrays

![First render (fresh process, cold template cache) — Objects as arrays](svg/view-engine/entities-array-warm-cost.svg)

### Memory per run — Objects as arrays

![Memory per run — Objects as arrays](svg/view-engine/entities-array-memory.svg)

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 31.524 | 0.086 | 0.081 | 0.079 | 0.109 | 2.43 | 3.19 |
| Native | 1.260 | 0.109 | 0.103 | 0.097 | 0.136 | 1.69 | 2.15 |
| Plates | 3.806 | 0.116 | 0.109 | 0.105 | 0.142 | 1.76 | 2.15 |
| Stempler | 65.744 | 0.124 | 0.118 | 0.112 | 0.147 | 2.51 | 2.93 |
| Latte | 95.980 | 0.251 | 0.241 | 0.229 | 0.294 | 2.97 | 8.40 |
| Blade | 39.877 | 0.272 | 0.263 | 0.246 | 0.325 | 3.09 | 3.39 |
| Twig | 66.170 | 0.359 | 0.347 | 0.327 | 0.419 | 3.04 | 3.31 |

### What the columns are

- **First render** — the first request after a deploy, in a fresh process per engine: boot, compile, cache write, one render. The template cache is cold.
- **Mean / Median / Min / p95** — over every individual render across all runs.
- **Retained** — heap still held after a whole run, after a gc pass, in a fresh process.
- **Peak** — the same run's high-water mark, where the first compile's transient allocation lives. Not a second measurement of Retained.

---

> **Auto-generated.** Reproduce with:
> `php -d opcache.enable_cli=1 benchmarks/view-engine/run.php --engines=native,clarity,plates,blade,twig,stempler,latte --iterations-per-run=10000 --runs=30 --items=200 --out=results/<date>`
> then `php scripts/view-engine-report.php --dataset=benchmarks/view-engine/results-<date>.json`. Do not edit by hand — re-run the harness to update it.

Every chart is a plain SVG generated from the result JSON, so the numbers and the diagrams can never disagree.
