<?php

declare(strict_types=1);

/**
 * Filler routes — 100 routes so the Symfony route table matches the other benchmark
 * apps in both size and shape.
 *
 * The mix is defined once in bench-filler-routes.php at the repo root rather than
 * copied here: 70 static + 10 typed param + 10 nested params + 10 wildcard. The three
 * dynamic groups are the point — without them Symfony would only ever be asked to
 * match literals, which is the cheapest case for any router and not what this
 * comparison is meant to measure.
 */

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $filler = require dirname(__DIR__, 4) . '/bench-filler-routes.php';

    for ($i = 1; $i <= $filler['statics']; $i++) {
        $routes->add("filler_{$i}", "/filler/{$i}")
            ->controller(\App\Symfony\Controller\BenchController::class . '::filler')
            ->methods(['GET']);
    }

    // The index is a static segment, so each of the ten in a group is a distinct path.
    foreach ($filler['groups'] as $group) {
        for ($i = 1; $i <= $filler['per_group']; $i++) {
            $route = $routes
                ->add("filler_{$group['segment']}_{$i}", match ($group['kind']) {
                    'typed'    => "/filler/{$group['segment']}/{$i}/{id}",
                    'nested'   => "/filler/{$group['segment']}/{$i}/{id}/posts/{postId}",
                    'wildcard' => "/filler/{$group['segment']}/{$i}/{path}",
                })
                ->controller(\App\Symfony\Controller\BenchController::class . '::filler')
                ->methods(['GET']);

            match ($group['kind']) {
                'typed'    => $route->requirements(['id' => '\d+']),
                'nested'   => $route->requirements(['id' => '\d+', 'postId' => '\d+']),
                'wildcard' => $route->requirements(['path' => '.+']),
            };
        }
    }
};
