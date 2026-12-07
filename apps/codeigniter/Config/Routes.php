<?php

declare(strict_types=1);

/**
 * CodeIgniter 4 benchmark app — Routes.
 *
 * Same paths as the azera/spiral apps: core benchmark endpoints, query-
 * builder variants, REST API and all feature demos.  ~100 filler routes
 * keep route-table size parity.
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// --- 404 handling --------------------------------------------------------
// CI4's own 404 policy, used instead of letting the exception escape.
//
// CodeIgniter::run() catches PageNotFoundException and calls
// display404errors(), which — when no override is registered — rethrows
// PageNotFoundException. That rethrow is correct for FPM (the global handler
// prints the error page) but wrong for this harness: run(null, true) hands the
// response back to the caller, so the rethrow escaped to the adapter and every
// missing route and wrong method surfaced as
// "500 CodeIgniter\Exceptions\PageNotFoundException: ...".
//
// Registering the override is CI4's documented way to answer a 404 yourself, and
// it makes display404errors() return a real 404 response. The method-mismatch
// case (PageNotFoundException::forMethodNotFound) goes through the same catch.
$routes->set404Override(static fn(): string => '404 Not Found');

// --- Core benchmark endpoints -------------------------------------------
$routes->get('/echo', 'Bench::echo');
$routes->get('/', 'Bench::index');
$routes->get('/items', 'Bench::list');
// GET /items with the row shape reduced to plain arrays: the single-variable
// control for /items (see Bench::listFast()). Declared before /items/(:num) so
// the literal segment is not swallowed by the numeric placeholder.
$routes->get('/items-fast', 'Bench::listFast');
$routes->get('/items/(:num)', 'Bench::show/$1');
$routes->post('/items', 'Bench::create');

// --- Query builder variants (no ORM hydration) ---------------------------
$routes->get('/items-qb', 'Bench::listQb');
$routes->get('/items-qb/(:num)', 'Bench::showQb/$1');
$routes->post('/items-qb', 'Bench::createQb');

// --- REST API ------------------------------------------------------------
// Routing cost in the deep 'api' bucket with a constant handler and no ORM:
// the only endpoint whose measured time is route matching. Declared before
// /api/items/(:num) so the literal segment is matched first.
$routes->get('/api/routing/(:num)', 'Bench::routing/$1');
$routes->get('/api/items', 'Api::index');
// Declared before /api/items/(:num): CI4 matches top-down, so a literal
// segment placed after the (:num) placeholder would be swallowed by it.
$routes->get('/api/items-fast', 'Api::indexFast');
$routes->get('/api/items/(:num)', 'Api::show/$1');
$routes->post('/api/items', 'Api::create');

// --- Feature demo endpoints ----------------------------------------------
$routes->get('/features', 'Feature::index');
$routes->get('/features/aop-tx-direct', 'Feature::aopDirect');
$routes->get('/features/aop-cache-direct', 'Feature::aopCacheDirect');
$routes->get('/features/log', 'Feature::log');
$routes->get('/features/db-events', 'Feature::dbEvents');
$routes->get('/features/events', 'Feature::events');
$routes->get('/features/validation', 'Feature::validation');
$routes->get('/features/config', 'Feature::config');
$routes->get('/features/rate-limit', 'Feature::rateLimit');
// The lifecycle row. Its hook is an `after` FILTER, not a route-level callback: CI4
// attaches filters by URI pattern in Config\Filters::$filters, which is why the route
// itself looks like any other.
$routes->get('/features/lifecycle-hooks', 'Feature::lifecycleHooks');

// --- Filler routes (route-table size parity) -----------------------------
// The mix is defined once in bench-filler-routes.php at the repo root, shared with
// the other six apps: 70 static + 10 typed param + 10 nested params + 10 wildcard.
// The index is part of the static portion so the ten routes in each group are
// distinct paths rather than ten registrations of one placeholder.
$filler = require dirname(__DIR__, 3) . '/bench-filler-routes.php';

foreach (range(1, $filler['statics']) as $i) {
    $routes->get("/filler/{$i}", 'Bench::filler/' . $i);
}

foreach ($filler['groups'] as $group) {
    for ($i = 1; $i <= $filler['per_group']; $i++) {
        $routes->get(match ($group['kind']) {
            'typed'    => "/filler/{$group['segment']}/{$i}/(:num)",
            'nested'   => "/filler/{$group['segment']}/{$i}/(:num)/posts/(:num)",
            'wildcard' => "/filler/{$group['segment']}/{$i}/(:any)",
        }, 'Bench::filler');
    }
}
