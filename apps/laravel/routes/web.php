<?php

/**
 * Routes for the Laravel benchmark app.
 *
 * Mirrors Spiral's AppRoutesBootloader: 8 benchmark endpoints + features
 * index + 11 feature routes + 100 filler routes for route-table parity.
 */

use App\Laravel\Http\Controllers\ApiController;
use App\Laravel\Http\Controllers\BenchController;
use App\Laravel\Http\Controllers\FeatureController;
use Illuminate\Support\Facades\Route;

Route::get('/echo', [BenchController::class, 'echo']);
Route::get('/', [BenchController::class, 'index']);

// --- ORM endpoints ---------------------------------------------------------
Route::get('/items', [BenchController::class, 'list']);
// GET /items with Eloquent hydration off: the single-variable control for /items
// (see BenchController::listFast()). Declared before /items/{id} so the literal
// segment is not swallowed by the id constraint.
Route::get('/items-fast', [BenchController::class, 'listFast']);
Route::get('/items/{id}', [BenchController::class, 'show'])->whereNumber('id');
Route::post('/items', [BenchController::class, 'create']);

// --- Query builder endpoints (no ORM hydration) ----------------------------
Route::get('/items-qb', [BenchController::class, 'listQb']);
Route::get('/items-qb/{id}', [BenchController::class, 'showQb'])->whereNumber('id');
Route::post('/items-qb', [BenchController::class, 'createQb']);

// --- Feature demos ----------------------------------------------------------
Route::get('/features', [FeatureController::class, 'index']);
Route::get('/features/aop-tx-direct', [FeatureController::class, 'aopDirect']);
Route::get('/features/aop-cache-direct', [FeatureController::class, 'aopCacheDirect']);
Route::get('/features/log', [FeatureController::class, 'log']);
Route::get('/features/db-events', [FeatureController::class, 'dbEvents']);
Route::get('/features/events', [FeatureController::class, 'events']);
Route::get('/features/validation', [FeatureController::class, 'validation']);
Route::get('/features/config', [FeatureController::class, 'config']);
Route::get('/features/rate-limit', [FeatureController::class, 'rateLimit']);
// The lifecycle row. The middleware is attached HERE rather than in the kernel's
// global stack: no other entrant runs a middleware stack on the benchmark rows, so a
// global registration would charge this work to every row. See
// App\Laravel\Http\Middleware\LifecycleHookMiddleware.
Route::get('/features/lifecycle-hooks', [FeatureController::class, 'lifecycleHooks'])
    ->middleware(\App\Laravel\Http\Middleware\LifecycleHookMiddleware::class);

// --- Filler routes (route-table size parity with other apps) ----------------
// Pointed at a CONTROLLER METHOD, not a closure. A closure route cannot be part of a
// `route:cache` table as plain data, and every other app in this suite already uses a
// method for its fillers. These routes are never dispatched by the benchmark; they
// exist so every framework matches against a route table of the same size and the
// same SHAPES -- see bench-filler-routes.php at the repo root for why the mix is
// defined once rather than left to each app's own taste.
$filler = require dirname(__DIR__, 3) . '/bench-filler-routes.php';

for ($i = 1; $i <= $filler['statics']; $i++) {
    Route::get("/filler/{$i}", [BenchController::class, 'filler']);
}

// The index sits in the static part of the path, which is what makes each of the ten
// a distinct route rather than ten registrations of one placeholder.
foreach ($filler['groups'] as $group) {
    for ($i = 1; $i <= $filler['per_group']; $i++) {
        $path = match ($group['kind']) {
            'typed'    => "/filler/{$group['segment']}/{$i}/{id}",
            'nested'   => "/filler/{$group['segment']}/{$i}/{id}/posts/{postId}",
            'wildcard' => "/filler/{$group['segment']}/{$i}/{path}",
        };

        $route = Route::get($path, [BenchController::class, 'filler']);

        // Each group constrains its placeholders the way a real app would, so the
        // matcher has to evaluate a typed pattern rather than a catch-all.
        match ($group['kind']) {
            'typed'    => $route->whereNumber('id'),
            'nested'   => $route->whereNumber(['id', 'postId']),
            'wildcard' => $route->where('path', '.*'),
        };
    }
}
