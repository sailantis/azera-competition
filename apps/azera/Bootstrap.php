<?php
/**
 * Azera benchmark bootstrap.
 *
 * Wires AppContext with SQLite, ClarityEngine views, and the 4 benchmark
 * routes.  Called by AzeraAdapter::bootstrap().
 */

namespace App\Azera;

use App\Azera\Controllers\BenchController;
use Azera\Aop\Cache as CacheAdvice;
use Azera\Aop\CacheInterceptor;
use Azera\Aop\Transactional;
use Azera\Aop\TransactionalInterceptor;
use Azera\AppContext;
use Azera\Cache\ArrayCache;
use Azera\Core\Engines\ClarityEngine;
use Azera\Core\ViewEngine;
use Azera\Db\Database;
use Azera\Event\EventDispatcher;
use Azera\Queue\QueueInterface;
use Azera\Queue\SyncQueue;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class Bootstrap
{
    /**
     * The four sentinel rows the write endpoints address, one per route, so
     * no two write rows ever measure a write to the same row:
     *
     *   POST /items          -> SENTINEL_ORM_ID    (HTML, ORM)
     *   POST /items-qb       -> SENTINEL_QB_ID     (HTML, query builder)
     *   POST /api/items      -> SENTINEL_API_ID    (JSON, ORM)
     *   GET  /features/*-tx  -> SENTINEL_FEATURE_ID (AOP transaction demo)
     *
     * The values are the same in all seven apps. These were literals
     * scattered across the controller and the services — the same drift that
     * let another app's API row write the row its ORM row owns.
     */
    public const SENTINEL_ORM_ID     = 999999;
    public const SENTINEL_QB_ID      = 999997;
    public const SENTINEL_API_ID     = 999998;
    public const SENTINEL_FEATURE_ID = 888800;

    /**
     * Wiring memo — static so it survives the fresh AppContext a
     * worker-mode re-bootstrap would otherwise create. The route table is
     * static data (like CI4's RouteCollection service): re-registering
     * ~120 routes on every warm recycle cost ~0.38 ms of pure rebuild.
     * Keyed by dbPath so separate contexts (different databases) never
     * share a table.
     *
     * @var array<string, AppContext>
     */
    private static array $wired = [];

    /**
     * Forget the wiring memo — the next boot() rebuilds everything (fresh
     * AppContext, route table, services). verify.php/tests call this to get
     * true cold isolation; the benchmark's cold mode runs each app in its
     * own child process, where the memo is empty anyway.
     */
    public static function forget(): void
    {
        self::$wired = [];
        AppContext::reset();
    }

    public static function boot(string $dbPath): AppContext
    {
        $ctx = self::$wired[$dbPath] ?? null;

        if ($ctx !== null) {
            // Worker-mode re-bootstrap: the singleton AppContext already
            // carries the fully wired route table, dispatcher and services.
            // Request-scoped state was reset by clearRequestScope() after
            // the previous request (the RequestScoped contract) — nothing
            // to rebuild here beyond handing back the same context.
            AppContext::setInstance($ctx);
            return $ctx;
        }

        // Fresh singleton for cold-mode reproducibility
        AppContext::setInstance(new AppContext());
        $ctx = AppContext::instance();

        // --- Database (SQLite) ---
        // Use a factory so we can configure PRAGMAs right after connecting.
        //
        // The statement cache stays OFF for every published run. It is
        // EXPERIMENTAL and its end-to-end effect is below this harness's noise
        // floor (see Database::useStatementCache() for the measurements), so
        // enabling it would move published numbers by an amount the run cannot
        // distinguish from zero.
        //
        // The switch exists so a future A/B can measure the two arms on this app
        // without editing the app: AZERA_STATEMENT_CACHE=1 turns it on. It is
        // read from the environment, so a run that does not set it is unchanged.
        $statementCache = getenv('AZERA_STATEMENT_CACHE') === '1';

        $ctx->dbManager()->set('default', function () use ($dbPath, $statementCache) {
            $db = new Database('sqlite:' . $dbPath);
            if ($statementCache) {
                $db->useStatementCache();
            }
            // WAL + busy timeout so POST (write) iterations don't lock.
            $db->query('PRAGMA journal_mode = WAL');
            $db->query('PRAGMA busy_timeout = 5000');
            // synchronous=NORMAL, not SQLite's FULL default. Under WAL, FULL makes
            // every commit fsync the WAL, and when autocheckpoint fires the commit
            // pays milliseconds instead of microseconds. Measured on the bench VM on
            // 600 write requests: FULL gave p99 1.2 ms and 8 outliers over 1 ms;
            // NORMAL removes the stall without changing durability semantics that
            // matter for a benchmark DB (a crash can lose the last commits, which
            // this workload never observes). Laravel's entrant already configured
            // NORMAL, so leaving the others on FULL had the pack measuring two
            // different storage configurations. See tests/SqlitePragmaParityTest.php.
            $db->query('PRAGMA synchronous = NORMAL');
            return $db;
        });

        // Tell the Item model to use the default role
        //Item::setDefaultRole('default');

        // The shared locale/platform resolver. `bench-view-globals.php` defines
        // plain (namespace-less) functions, so whoever uses them must load them;
        // the FPM entry script did, which is why the dependency went unnoticed until
        // the in-process harness called boot() with no entry script in front of it.
        require_once dirname(__DIR__, 2) . '/bench-view-globals.php';

        // --- Views (Clarity) ---
        // Register a deferred factory on the container instead of calling
        // $ctx->view() at boot: boot never renders, so the Clarity class
        // stack must not be autoloaded here. The engine is built on the
        // first render (inside dispatch).
        $cacheDir = __DIR__ . '/../../data/cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0777, true);
        }
        $viewsPath = __DIR__ . '/Views';
        // Register the Clarity view engine lazily because not all requests need to render views.
        //
        // setRevalidateFreq(60) puts the template cache on the same schedule as the
        // route cache below, the pool's `opcache.validate_timestamps=0` and php-fpm's
        // own `opcache.revalidate_freq = 60`. Without it Clarity stats every template
        // dependency on every render -- the one filesystem check a real production
        // deploy of this app does not perform per request, since the deploy path
        // clears both caches.
        $ctx->set(ViewEngine::class, fn() =>
            (new ClarityEngine())
                ->setExtension('.clarity.html')
                ->setViewPath($viewsPath)
                ->setCachePath($cacheDir)
                ->setRevalidateFreq(60)
                // Boot-time DEFAULTS for the two view vars, from the SAME shared
                // resolver the middleware calls (bench-view-globals.php). These exist
                // so a render with no request in scope (the template tests render the
                // layout directly) still produces a footer. A real request is
                // overwritten by RequestContextMiddleware before the render, which is
                // why this must stay a cheap default and not the only resolution.
                //
                // REQUIRED HERE, not assumed. The functions live in a plain
                // (namespace-less) file that the FPM entry script happens to require,
                // so before this guard the boot only worked when it was reached
                // THROUGH that script — the in-process harness and any other transport
                // died with "Call to undefined function
                // App\Azera\benchViewGlobalsFromGlobals()". `require_once` keeps the
                // entry script's own require harmless.
                ->setVars(\benchViewGlobalsFromGlobals()));

        // --- Routes ---
        $router = $ctx->router();

        // --- Route cache ---
        // Declaring every route inside a cached() unit is what turns the cache on: the
        // first read either `require`s the compiled table or rebuilds it from the units
        // and writes it. This app compiles to a 118-route, 62 KB table, the same order as
        // the framework's 120-route homepage measurement (191 us -> 5.7 us per request).
        //
        // The path is explicit rather than the derived temp default because a deploy hook
        // warms it: temp/ is gitignored and excluded from the VM sync, so it is created
        // fresh on every host. It is a DEDICATED SUBDIRECTORY rather than temp/routes.php
        // directly because Router::assertSafeCacheDir() refuses a group/world-writable
        // directory (mode & 0o022), and temp/ itself is 0775 on a host with umask 002 --
        // it is the harness's shared scratch dir, created by several callers including
        // some that ask for 0777. Naming a directory that does not exist yet lets the
        // framework create it at 0700, which is the mode it requires; pointing at temp/
        // meant the cache silently degraded to rebuilding on every request, which made
        // this whole change measure nothing.
        //
        // 60 seconds matches the Clarity template cache above and the FPM pool's
        // `opcache.validate_timestamps=0`: a long-lived worker re-checks the watched
        // files at most once a minute instead of on every request. Under php-fpm a
        // process serves one request, so the setting costs nothing there.
        $router->setCachePath(__DIR__ . '/../../temp/routes/routes.php');
        $router->setRevalidateFreq(60);

        // Benchmark endpoints (the ones we actually time).
        // Use the controller() group with a callback so the group stack
        // is automatically restored afterwards.
        $router->cached(__FILE__, function (\Azera\Core\Router $router): void {
            $router->controller(BenchController::class, function (\Azera\Core\Router $r) {
                // The framework floor: routed and dispatched, no work after that.
                $r->get('/echo', '::echoAction');

                // Every route below renders a template that extends
                // `layouts/app.clarity.html`, so every one of them reads `locale` /
                // `platform` and belongs in the `web` group. `/echo` above is the one
                // route in this group that renders nothing — keep it outside.
                $r->middleware('web', function () use ($r) {
                    // ORM endpoints (model hydration)
                    // GET /items with the identity map removed and nothing else changed:
                    // the single-variable control for /items (see listFastAction).
                    $r->get('/items-fast', '::listFastAction');
                    $r->post('/items', '::createAction');

                    // HTML routes
                    $r->get('/', '::indexAction');
                    $r->get('/items', '::listAction');
                    $r->get('/items/{id:int}', '::showAction');

                    // Query Builder endpoints (no model hydration)
                    $r->get('/items-qb', '::listQbAction');
                    $r->get('/items-qb/{id:int}', '::showQbAction');
                    $r->post('/items-qb', '::createQbAction');
                });
            });

            // --- Fill routes ---
            // 100 dummy routes to simulate a real project's route table.
            // We never dispatch these — they exist only so the router has a
            // realistic number of entries to search through on every match.
            // Mix of static, parametric, grouped, and multi-method routes.
            //
            // Inside this unit rather than beside it: every route has to live in a
            // cached() block or the first read refuses the registration outright, and a
            // route outside one would silently fall out of the compiled table.
            self::registerFillerRoutes($router);
        });

        // --- Dispatcher + Route-Scoped Middleware ---
        $dispatcher = $ctx->dispatcher();
        $dispatcher->setBaseNamespace('\App\Azera\Controllers');

        // The view-context group: resolves `locale` / `platform` for
        // `layouts/app.clarity.html`, the only template that reads them.
        //
        // WHY MIDDLEWARE AND NOT BOOT. Laravel stamps the same two vars once per boot
        // (`View::share()` in `AppServiceProvider::boot()`), and this app briefly
        // copied it. That only works for a CONSTANT: at boot no request exists, so
        // `AppContext::request()` resolves the container's empty default and every
        // footer on the resident arms read `en_US` no matter what the client sent —
        // while the FPM arm, whose entry script re-runs per request, resolved the real
        // header. Two arms, two answers, from the same app. Resolving per request puts
        // them back on one path, because `Kernel::handle()` publishes the live request
        // into the context before the middleware chain runs.
        //
        // WHY NOT GLOBAL. Every JSON route (`/echo`, every `/api` endpoint, every
        // feature demo) returns without rendering, so a global group would charge
        // header parsing to rows that never read the result — the same fault that got
        // `SecurityHeadersMiddleware` deleted.
        //
        // WHY NOT JUST THE THREE ORIGINAL ROUTES. `/items-fast`, `/items-qb`,
        // `/items-qb/{id}` and both POST routes render these layouts too; they were
        // simply missing from the first definition and printed a footer with no locale
        // at all. `tests/ViewGlobalsCoverageTest.php` enumerates every rendering route
        // from the controller source and fails if one is not in this group.
        //
        // CLASS STRING, not an instance: `Dispatcher::normalizeMiddleware()` builds it
        // on the first request that runs the group, so registering costs one array
        // append at boot.
        $dispatcher->defineMiddlewareGroup('web', [
            \App\Azera\Middleware\RequestContextMiddleware::class,
        ]);

        // The lifecycle-hook group for `GET /features/lifecycle-hooks` alone. Separate
        // from `web` because it does different work: `web` resolves the two view vars
        // the HTML layouts read, while this one rewrites the response (a marker header
        // plus status 203) and exists to make the lifecycle row measurable.
        $dispatcher->defineMiddlewareGroup('lifecycle', [
            \App\Azera\Middleware\LifecycleHookMiddleware::class,
        ]);


        // --- Enterprise Infrastructure (PSR-3/14/16 + AOP) ---
        //
        // Split into CONTEXT GROUPS rather than one eager block. The benchmark's own
        // `/echo` comment calls that route "the framework floor", and it is: it reads
        // nothing but a constant. Charging it for the AOP interceptor registry, the
        // proxy cache directory probe and the cache/queue wiring was 21 us of a 46 us
        // boot — measured on the bench VM, decomposed as 15 us in
        // registerInterceptors() (6 of which was merely autoloading AopRuntime) and
        // 5 us of is_dir/fileperms.
        //
        // So: the services every route may touch stay in the baseline, and the rest
        // becomes a named group a route has to ask for. `/echo` asks for nothing.
        self::registerCoreServices($ctx);

        // Context groups: the wiring a route has to ASK for. Registered once on the
        // dispatcher — which is the only object that runs them, because it is the only
        // object that runs after `match()` — and required per route with
        // `$router->context(...)` further down. The router records only the NAME on
        // each route, as data, so it survives the route cache.
        $dispatcher->defineContextGroup('aop', static function (AppContext $ctx): void {
            self::activateAop($ctx);
        });
        $dispatcher->defineContextGroup('logging', static function (AppContext $ctx): void {
            self::activateLogging($ctx);
        });

        // --- FeatureService (autowired so AOP proxy is generated) ---
        // Registered as a class string (no factory) so AppContext::build()
        // generates the AOP proxy.  The constructor receives AppContext
        // which is already available as a registered service.
        $ctx->set(\App\Azera\Services\FeatureService::class);

        // --- Config ---
        // Register a Config instance with a small nested array so the
        // /features/config demo can read dot-notation keys.
        $ctx->set(\Azera\Config\Config::class, new \Azera\Config\Config([
            'app' => ['name' => 'azera-competition', 'env' => 'bench'],
            'db'  => ['dsn' => 'sqlite:data/bench.sqlite', 'driver' => 'sqlite'],
        ]));

        // --- Session middleware (needed for CSRF demo) ---
        // IMPORTANT: registered as a NAMED GROUP, NOT globally. In CLI
        // mode (verify.php / run.php) output is echoed before dispatch, so
        // session_start() fails ("headers already sent") and leaves
        // $_SESSION null, which crashes SessionMiddleware. Scoping it to
        // only the /features/security routes keeps the benchmark endpoints
        // free of session overhead (fair comparison with the other 5
        // frameworks) while preserving the CSRF demo over HTTP.
        $dispatcher->defineMiddlewareGroup('session', [
            // Class string for the same reason as the `web` group above: only the
            // two `/features/security` routes run this group, so the boot must not
            // load `SessionMiddleware` (and its session/cookie graph) for `/`.
            \Azera\Http\SessionMiddleware::class,
        ]);

        // --- Feature Demo Routes ---
        // Endpoints that exercise the new enterprise features (AOP,
        // events, cache, logging, security).  These don't interfere
        // with benchmark routes. A second cached() unit, because a unit is the natural
        // granularity for a source file and the table must be entirely attributable to
        // cached() blocks.
        $router->cached(__FILE__, function (\Azera\Core\Router $router): void {
            $router->controller(\App\Azera\Controllers\FeatureController::class, function (\Azera\Core\Router $r) {
                // The one RENDERING route in this group: `features/index.clarity.html`
                // extends the same layout, so it reads the same two vars. Every route
                // below it returns JSON and stays outside the group.
                $r->middleware('web', function () use ($r) {
                    $r->get('/features', '::indexAction');
                });

                // --- context('aop') ---
                // Every route whose handler reaches a proxied FeatureService. The
                // activator wires the proxy cache directory and the interceptor
                // registry; without it the proxy is never built and the #[Transactional]
                // / #[Cache] methods run raw, so this is a correctness requirement
                // before it is an optimisation.
                //
                // `/features/aop-tx-explicit` is in here too even though it builds its
                // own Pipeline: the pipeline needs the SAME interceptor instances, and
                // `AopRuntime::$plans` is keyed by the factory namespace that the cache
                // directory determines.
                $r->context('aop', function () use ($r) {
                    $r->get('/features/aop-tx', '::aopAction');
                    $r->get('/features/aop-tx-explicit', '::aopExplicitAction');
                    $r->get('/features/aop-tx-direct', '::aopDirectAction');
                    $r->get('/features/aop-cache', '::aopCacheAction');
                    $r->get('/features/aop-cache-direct', '::aopCacheDirectAction');
                    // Reads the cache and writes through MemoryLogger.
                    $r->context('logging', function () use ($r) {
                        $r->get('/features/log', '::logAction');
                    });
                });

                // Db events: the listener graph comes from the baseline dispatcher,
                // but the route reads the event log and reports the logger's records.
                $r->context('logging', function () use ($r) {
                    $r->get('/features/db-events', '::dbEventsAction');
                });

                $r->get('/features/validation', '::validationAction');
                $r->get('/features/config', '::configAction');
                $r->get('/features/events', '::eventsAction');
                $r->get('/features/rate-limit', '::rateLimitAction');

                // The lifecycle row: one route, one hook group. Applying the hook here
                // rather than globally is deliberate — no other entrant runs a
                // middleware stack on the benchmark rows (see the `web` group's
                // comment), so a global hook would charge this row's cost to every
                // other one.
                $r->middleware('lifecycle', function () use ($r) {
                    $r->get('/features/lifecycle-hooks', '::lifecycleHooksAction');
                });

                // CSRF demo needs a real session — apply the 'session' group
                // only to these routes.
                $r->middleware('session', function () use ($r) {
                    $r->get('/features/security', '::securityAction');
                    $r->post('/features/security', '::securityPostAction');
                });
            });
        });

        // --- REST API Routes ---
        // A dedicated JSON API category.  Every framework implements the
        // same /api endpoints so routing + controller + JSON
        // serialization overhead is compared apples-to-apples.
        $router->cached(__FILE__, function (\Azera\Core\Router $router): void {
            $router->controller(\App\Azera\Controllers\ApiController::class, function (\Azera\Core\Router $r) {
                $r->get('/api/items', '::indexAction');
                // Routing cost in the DEEP 'api' bucket, with a constant handler and
                // no database access: the only endpoint whose measured time is route
                // matching. Declared BEFORE /api/items/{id:int} so the literal
                // segment is not swallowed, exactly as /api/items-fast is.
                $r->get('/api/routing/{id:int}', '::routingAction');
                // /api/items with hydration switched off: the single-variable
                // control for /api/items (see indexFastAction). Declared before
                // the {id:int} placeholder so the literal segment wins.
                $r->get('/api/items-fast', '::indexFastAction');
                $r->get('/api/items/{id:int}', '::showAction');
                $r->post('/api/items', '::createAction');
            });
        });

        // Memoize the wired context per dbPath so a worker-mode re-bootstrap
        // (same process, same database) can skip straight to the request
        // loop. CI4 parity: its RouteCollection service also loads once per
        // process; request-scoped state resets via clearRequestScope().
        self::$wired[$dbPath] = $ctx;

        return $ctx;
    }

    /**
     * Services that any route may resolve, registered on every boot.
     *
     * Deliberately small. Everything here is either a lazy factory (so it costs one
     * array write and no construction) or something a request that never mentions it
     * still cannot avoid: the PSR-14 dispatcher, because the database pipeline
     * resolves it, and the demo services, because their class names are referenced
     * by controller signatures that the container autowires.
     *
     * What is NOT here is the AOP interceptor registry and the logging stack. Both
     * moved into context groups (see activateAop() / activateLogging()), which is
     * what makes `GET /echo` cost 21 us less on the bench VM.
     */
    private static function registerCoreServices(AppContext $ctx): void
    {
        // --- PSR-14 Event Dispatcher ---
        //
        // LAZY. Kept in the baseline rather than a context group because the
        // database pipeline resolves it for query/transaction events on any route
        // that touches SQL — including routes that ask for no group at all.
        $ctx->setLazy(EventDispatcherInterface::class, function () {
            $dispatcher = new EventDispatcher();
            $dispatcher->listen(
                \App\Azera\Events\ItemCreated::class,
                \App\Azera\Events\Listener\ItemCreatedListener::class,
            );
            // Db event listeners — one handler per concrete event class.
            // EventDispatcher also resolves listeners for parent classes
            // and interfaces, so each registration covers its subtype.
            $dispatcher->listen(
                \Azera\Db\Event\QueryExecuted::class,
                \App\Azera\Events\Listener\DatabaseEventListener::class,
            );
            $dispatcher->listen(
                \Azera\Db\Event\StatementPrepared::class,
                \App\Azera\Events\Listener\DatabaseEventListener::class,
            );
            $dispatcher->listen(
                \Azera\Db\Event\TransactionStarted::class,
                \App\Azera\Events\Listener\DatabaseEventListener::class,
            );
            $dispatcher->listen(
                \Azera\Db\Event\TransactionCommitted::class,
                \App\Azera\Events\Listener\DatabaseEventListener::class,
            );
            return $dispatcher;
        });

        // --- PSR-16 Cache ---
        // Registered LAZILY even in the baseline: one array write, no construction.
        // It stays in the baseline rather than the `aop` group because
        // /features/aop-cache-direct reads it without going through a proxy, and a
        // route-scoped group would then have to be declared on two conceptually
        // different kinds of route.
        $ctx->setLazy(CacheInterface::class, fn() => new ArrayCache());

        // --- Queue ---
        $ctx->setLazy(QueueInterface::class, fn() => new SyncQueue());

        // --- Demo services (autowired) ---
        $ctx->setLazy(\App\Azera\Services\DbEventLog::class, static fn(): object => new \App\Azera\Services\DbEventLog());
        $ctx->setLazy(\App\Azera\Services\OrmDemoService::class, static fn(): object => new \App\Azera\Services\OrmDemoService());
    }

    /**
     * The `logging` context group: one in-memory PSR-3 logger.
     *
     * Runs only for routes that declare `context('logging', ...)`. The logger is the
     * one object in this app that is actually CONSTRUCTED at boot (~15 us measured on
     * the bench VM), so registering its factory on a route that never logs is pure
     * cost. The memoised factory still hands both ids the same instance.
     */
    private static function activateLogging(AppContext $ctx): void
    {
        $memoryLogger = static function (): \Psr\Log\LoggerInterface {
            static $logger = null;

            return $logger ??= new \App\Azera\Services\MemoryLogger();
        };
        $ctx->setLazy(\App\Azera\Services\MemoryLogger::class, $memoryLogger);
        $ctx->setLazy(LoggerInterface::class, $memoryLogger);
    }

    /**
     * The `aop` context group: proxy cache directory and interceptor registry.
     *
     * Runs only for routes that declare `context('aop', ...)`, which is what removes
     * 21 us from every other route's boot on the bench VM.
     */
    private static function activateAop(AppContext $ctx): void
    {
        // AOP cache dir for file-based proxy generation.
        //
        // Same rule as the route cache above, and for the same reason:
        // ProxyFactory::assertSafeCacheDir() refuses to `require` generated code
        // out of a group/world-writable directory (mode & 0o022), because a file
        // another user can replace is a file another user can make us execute. So
        // the APP owns the directory and creates it 0700, rather than pointing at
        // a path the harness's own `mkdir(0777)` had already made 0775.
        //
        // This bit exactly once and only on the VM: data/aop had been created 0775
        // by an earlier run, before the framework grew the check, so every
        // /features/aop-tx and /features/aop-tx-direct request turned into
        // "RuntimeException: AOP proxy cache directory is group/world writable"
        // -> a 500 -> an aborted benchmark. Locally the directory either did not
        // exist (ProxyFactory created it 0700) or Windows has no mode bits to
        // inspect, so nothing failed until a stale Linux directory was reused.
        //
        // Tighten an existing directory as well: a checkout that already has a
        // 0775 data/aop keeps failing otherwise, and `chmod` on our own directory
        // is harmless when it is already 0700.
        $aopCacheDir = __DIR__ . '/../../data/aop';
        if (!is_dir($aopCacheDir) && !@mkdir($aopCacheDir, 0700, true) && !is_dir($aopCacheDir)) {
            // Let ProxyFactory report the failure with its own message; it stats
            // the directory before loading anything and names the path.
        } elseif (\DIRECTORY_SEPARATOR !== '\\') {
            $perms = @fileperms($aopCacheDir);
            if ($perms !== false && ($perms & 0x0022) !== 0) {
                @chmod($aopCacheDir, 0700);
            }
        }

        $ctx->setAopCacheDir($aopCacheDir);

        // Interceptors as FACTORIES: built once, on the first advised-class
        // construction (proxy build), not at boot. The eager versions pulled
        // ArrayCache + DatabaseManager + all interceptor classes into the
        // cold-boot path; AOP requests resolve them on first use instead.
        //
        // Registered in ONE call. Each `registerInterceptor()` has to evict
        // resolved advised services, clear the advice memo and drop the proxy
        // factory; doing that per interceptor repeats the scan for a map that is
        // still empty, so the batch does the same work once.
        $ctx->registerInterceptors([
            Transactional::class => fn() => new TransactionalInterceptor($ctx->dbManager()),
            CacheAdvice::class   => fn() => new CacheInterceptor($ctx->cache()),
        ]);
    }

    /**
     * Register the filler routes so the table is the size of a real application.
     *
     * The mix itself lives in `bench-filler-routes.php` at the repo root, shared with
     * the six other apps. That file carries the full reasoning; the short version is
     * that this used to be Azera-only, cycling pools of sections and slugs modulo
     * their own length, which registered every /blog/<slug> path twice and stopped at
     * 83 registrations for a request of 100. Meanwhile the other six apps declared
     * 100 pure statics, so Azera was the only entrant asked to match a wildcard or a
     * nested typed param at all.
     *
     * Handlers are never dispatched.
     */
    private static function registerFillerRoutes(\Azera\Core\Router $router): void
    {
        /** @var array{statics: int, per_group: int, groups: list<array{segment: string, kind: string}>} $filler */
        $filler = require dirname(__DIR__, 2) . '/bench-filler-routes.php';

        for ($i = 1; $i <= $filler['statics']; $i++) {
            $router->get("/filler/{$i}");
        }

        // The index is a static segment, so each of the ten in a group is a distinct
        // path rather than ten registrations of one placeholder.
        foreach ($filler['groups'] as $group) {
            for ($i = 1; $i <= $filler['per_group']; $i++) {
                $router->get(match ($group['kind']) {
                    'typed'    => "/filler/{$group['segment']}/{$i}/{id{$i}:int}",
                    'nested'   => "/filler/{$group['segment']}/{$i}/{id{$i}:int}/posts/{post{$i}:int}",
                    'wildcard' => "/filler/{$group['segment']}/{$i}/{file{$i}:*}",
                });
            }
        }
    }
}
