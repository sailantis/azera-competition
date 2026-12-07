<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every AOP route must DECLARE the `aop` context group.
 *
 * What this pins, and why source level. A context group is lazy wiring: the
 * activator runs only when the matched route names it. That is the whole point —
 * `/echo` no longer pays the AOP interceptor registry — but it also means a route
 * that forgets to declare the group dispatches against a container with no
 * interceptors registered.
 *
 * That failure is SILENT, which is why it needs a static guard. Verified on the
 * bench VM: with `FeatureService` reverted to the raw class (no `Advised`), and
 * the `aop` group still declared on its routes, `GET /features/aop-tx` answered
 * **200 OK** with no `proxy_class` and an untransacted write. The endpoint's own
 * assertion (`is_proxied`) caught it in `verify.php`, but nothing in a benchmark
 * run would have: the row would have measured a bare method call and reported it
 * as Azera's AOP cost.
 *
 * The rule below is deliberately about the ROUTE TABLE, not about behaviour:
 * a live run can tell an advised call from a plain one, but only after paying for
 * the run. Registration is the half a unit test can hold — the same reasoning
 * FeatureRouteParityTest documents for missing routes.
 */
final class ContextGroupCoverageTest extends TestCase
{
    private static function repoRoot(): string
    {
        return str_replace('\\', '/', dirname(__DIR__));
    }

    private static function bootstrapSource(): string
    {
        $path = self::repoRoot() . '/apps/azera/Bootstrap.php';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * The routes that reach an advised `FeatureService` method.
     *
     * Each is named explicitly rather than derived, because "which action resolves
     * a proxied service" is a question the route table cannot answer — the answer
     * lives in the controller's signature.
     *
     * @return list<string>
     */
    public static function aopRoutes(): array
    {
        return [
            '/features/aop-tx',
            '/features/aop-tx-explicit',
            '/features/aop-tx-direct',
            '/features/aop-cache',
            '/features/aop-cache-direct',
        ];
    }

    public function testFeatureServiceIsMarkedAdvised(): void
    {
        $path = self::repoRoot() . '/apps/azera/Services/FeatureService.php';
        self::assertFileExists($path);

        $source = (string) file_get_contents($path);

        self::assertMatchesRegularExpression(
            '/class\s+FeatureService\s+implements\s+[^\{]*\bAdvised\b/',
            $source,
            'FeatureService must implement Azera\Aop\Advised, or no proxy is generated for it '
            . 'and the AOP rows measure a plain method call.',
        );

        self::assertStringNotContainsString(
            '#[Advised]',
            $source,
            'The #[Advised] class attribute no longer exists in 0.8.0; the marker is an interface.',
        );
    }

    public function testEveryAopRouteDeclaresTheAopContextGroup(): void
    {
        $source = self::bootstrapSource();

        // Find every `$r->context('aop', function () use ($r) { ... })` block and
        // collect the route patterns declared inside it.
        $inside = [];

        if (preg_match_all(
            "/\\\$r->context\\('aop',\\s*function\\s*\\(\\)\\s*use\\s*\\(\\\$r\\)\\s*\\{(.*?)\\n\\s*\\}\\);/s",
            $source,
            $blocks,
        )) {
            foreach ($blocks[1] as $block) {
                if (preg_match_all("/->get\\('([^']+)'/", $block, $m)) {
                    foreach ($m[1] as $pattern) {
                        $inside[] = $pattern;
                    }
                }
            }
        }

        self::assertNotSame([], $inside, 'no context(\'aop\', ...) block declares any route');

        foreach (self::aopRoutes() as $route) {
            self::assertContains(
                $route,
                $inside,
                "{$route} reaches an advised FeatureService method but is not declared inside "
                . "a context('aop', ...) block. Without the group no interceptor is registered, "
                . 'the proxy is never built, and the route answers 200 with the advice silently '
                . 'skipped — a benchmark row that reports Azera\'s AOP cost while measuring none of it.',
            );
        }
    }

    public function testEveryRequiredContextNameHasAnActivator(): void
    {
        $source = self::bootstrapSource();

        // The two halves of the contract, and the only thing that can go wrong now
        // that activators live in exactly one place: a route may require a name that
        // no `defineContextGroup()` ever registers. Activation skips unknown names by
        // design (a stale table must not 500), so the requirement is simply inert —
        // silently, and only for the routes that named it.
        preg_match_all("/->context\\('([^']+)'/", $source, $required);
        preg_match_all("/\\\$dispatcher->defineContextGroup\\('([^']+)'/", $source, $defined);

        self::assertNotSame([], $defined[1], 'no context group is registered on the dispatcher');

        foreach (array_unique($required[1]) as $name) {
            self::assertContains(
                $name,
                $defined[1],
                "a route requires context group '{$name}', but no "
                . "\$dispatcher->defineContextGroup('{$name}', ...) registers it. "
                . 'Activation skips unknown names, so those routes silently run unwired.',
            );
        }
    }

    public function testTheRouterIsNotAskedToHoldActivators(): void
    {
        // A second place to register an activator is a second place to forget one.
        // The router's job is to record the NAME on a route; guarding this keeps a
        // future convenience method from quietly reintroducing the split.
        $path = self::repoRoot() . '/../azera-framework/src/Core/Router.php';

        if (!is_file($path)) {
            // The framework checkout is not always beside the competition repo.
            self::markTestSkipped('framework source not present beside the competition repo');
        }

        self::assertStringNotContainsString(
            'function contextGroup(',
            (string) file_get_contents($path),
            'Router must not declare context group activators; the dispatcher owns them.',
        );
    }

    public function testTheBenchmarkEndpointsDeclareNoContextGroup(): void
    {
        $source = self::bootstrapSource();

        // `/echo` is "the framework floor". If an enterprise context ever creeps
        // onto it, that comment becomes a lie and the floor stops being a floor.
        foreach (['/echo', '/api/routing/{id:int}', '/items-fast'] as $route) {
            self::assertDoesNotMatchRegularExpression(
                "/\\\$r->context\\([^)]*,\\s*function[^}]*\\}\\);\\s*\\n[^}]*->get\\('"
                . preg_quote($route, '/') . "'/s",
                $source,
                "{$route} is a benchmark control row and must not activate enterprise wiring.",
            );
        }
    }
}
