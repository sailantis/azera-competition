<?php

declare(strict_types=1);

/**
 * Benchmark application kernel.
 *
 * Mirrors the official spiral/app skeleton boot sequence:
 *  - SYSTEM phase: core + tokenizer only.
 *  - LOAD phase (defineBootloaders): all framework bootloaders (Cycle, events,
 *    views, cache, validation, HTTP + routing). This phase is where the kernel
 *    fires the generic `booting`/`booted` callbacks — TokenizerListenerBootloader
 *    registers its scan/finalize hooks there, so the Cycle annotated locators
 *    (registered as tokenizer listeners by AnnotatedBootloader in this same
 *    phase) are correctly scanned and finalized.
 *  - APP phase (defineAppBootloaders): the app's own bootloaders.
 */

namespace App\Spiral;

use Spiral\Boot\Bootloader\CoreBootloader;
use Spiral\Bootloader\Http\HttpBootloader;
use Spiral\Bootloader\Http\ErrorHandlerBootloader;
use Spiral\Bootloader\Http\RouterBootloader;
use Spiral\Cache\Bootloader\CacheBootloader;
use Spiral\Cycle\Bootloader\AnnotatedBootloader;
use Spiral\Cycle\Bootloader\CycleOrmBootloader;
use Spiral\Cycle\Bootloader\DatabaseBootloader;
use Spiral\Cycle\Bootloader\SchemaBootloader;
use Spiral\Events\Bootloader\EventsBootloader;
use Spiral\League\Event\Bootloader\EventBootloader;
use Spiral\Tokenizer\Bootloader\TokenizerBootloader;
use Spiral\Tokenizer\Bootloader\TokenizerListenerBootloader;
use Spiral\Views\Bootloader\ViewsBootloader;
use Spiral\Stempler\Bootloader\StemplerBootloader;
use Spiral\Validator\Bootloader\ValidatorBootloader;

final class Kernel extends \Spiral\Framework\Kernel
{
    /**
     * WHY THIS KERNEL IS EXPENSIVE PER REQUEST, AND WHY THAT IS LEFT ALONE.
     *
     * Every (server, app) block is timed as its own FPM process, and this kernel
     * is built from scratch in each one. Measured 2026-12-02 on the bench VM,
     * inside the pool, over 200 steady-state requests: the entry script spends
     * 4.78 ms (p50) here before it dispatches anything, and `GET /echo` follows
     * at 7.26 ms. Symfony, on the same PHP/opcache/JIT/machine/pool, boots in
     * 0.91 ms and answers in 1.97 ms.
     *
     * The difference is a deployment model, not a bug: Symfony loads a container
     * dumped at build time, while this kernel builds the container and the 15
     * bootloaders below at runtime. Dispatch is NOT the problem - a warm
     * in-process `Http::handle()` costs 0.40 ms - and neither is the ORM:
     * `/items - /echo` is 0.85 ms, the cheapest of the seven entrants.
     *
     * Ruled out by measurement, so nobody re-derives them: file count (Symfony
     * includes more files and is 5x faster), the 100 filler routes (~1.0 ms, and
     * every app has them for route-table parity), the tokenizer read cache
     * (working: 51.8 ms without, 12.0 ms with), and the slugify/uri-handler/
     * lazy-pipeline singletons in AppRoutesBootloader (correctly shared).
     *
     * A compiled-container path would make this number smaller and is the obvious
     * next step, but it changes how Spiral is DEPLOYED rather than correcting a
     * measurement, so it belongs in its own experiment. See the "Fairness
     * caveats" section of the README, which publishes this as measured.
     */
    protected const SYSTEM = [
        CoreBootloader::class,
        TokenizerBootloader::class,
        TokenizerListenerBootloader::class,
    ];

    /**
     * @return array<int, class-string>
     */
    #[\Override]
    protected function defineBootloaders(): array
    {
        return [
            // Validation first: patches the `tokenizer` config in init()
            // (adds the validator source dir). Must run before the tokenizer
            // config object gets delivered to any consumer.
            ValidatorBootloader::class,

            // Cycle (DBAL + ORM + annotated entities)
            DatabaseBootloader::class,
            SchemaBootloader::class,
            CycleOrmBootloader::class,
            AnnotatedBootloader::class,

            // Events, cache, views
            // AppBootloader must init in this phase: it patches the `events`
            // config, which EventsBootloader::boot() delivers. All init
            // methods of a phase run before all boot methods, so an init()
            // here is guaranteed to land before that delivery.
            Bootloader\AppBootloader::class,
            EventsBootloader::class,
            EventBootloader::class,
            CacheBootloader::class,
            ViewsBootloader::class,
            StemplerBootloader::class,

            // HTTP + routing
            HttpBootloader::class,
            // Turns a routing miss / client error into an HTTP response instead
            // of letting it escape as an exception. Without it every 404 left
            // the framework as RouteNotFoundException, which the transport could
            // only report as a 500 — so the app had no working 404 at all, and
            // the entry script had to hand-roll one with `catch`.
            ErrorHandlerBootloader::class,
            RouterBootloader::class,
        ];
    }

    /**
     * @return array<int, class-string>
     */
    #[\Override]
    protected function defineAppBootloaders(): array
    {
        return [
            Bootloader\AppRoutesBootloader::class,
        ];
    }
}