<?php

declare(strict_types=1);

namespace App\Phalcon\Controller;

use App\Phalcon\Bootstrap;
use App\Phalcon\Model\Item;
use Phalcon\DataMapper\Pdo\Connection as DataMapperConnection;
use Phalcon\DataMapper\Query\QueryFactory;
use Phalcon\Mvc\Controller;
use Phalcon\Mvc\Dispatcher;

/**
 * The HTML endpoints, mirroring the other six apps' BenchController.
 *
 * A conventional Phalcon controller: `extends Phalcon\Mvc\Controller` (so the
 * dispatcher's no-argument construction works and `$this->request`, `$this->di`
 * and friends resolve through the container) with `...Action()` method names.
 * The dispatcher resolves this class by name and calls the action itself, which
 * is the same lifecycle the other six entrants' front controllers run.
 *
 * Actions return the rendered body as a string rather than writing to a
 * `Phalcon\Http\Response`. `Phalcon\Mvc\Application` treats a returned string as
 * the response body verbatim, so the benchmark adapters — which all return a
 * body and let the transport build the response — see the same lifecycle here as
 * everywhere else.
 */
final class BenchController extends Controller
{
    private const PAGE_SIZE = Bootstrap::PAGE_SIZE;
    private const SENTINEL_ORM_ID = Bootstrap::SENTINEL_ORM_ID;
    private const SENTINEL_QB_ID = Bootstrap::SENTINEL_QB_ID;

    /**
     * GET /echo — a constant handler through the whole HTTP path.
     *
     * The framework floor for this app: routing, dispatch, controller
     * instantiation, then three bytes.
     */
    public function echoAction(): string
    {
        return 'bench';
    }

    /**
     * GET /api/routing/{id} — routing cost with nothing after it.
     *
     * `/echo` is static, so the router can answer it without walking
     * candidates; this one carries a typed parameter and a constant handler, so
     * the measured time is matching and dispatch alone.
     */
    public function routingAction(): string
    {
        return 'routing';
    }

    /**
     * Router not-found target.
     *
     * Registered through `$router->notFound()`, so a path that matches nothing is
     * dispatched here instead of throwing out of the dispatcher with
     * "IndexController handler class cannot be loaded" — the normal Phalcon way to
     * own the 404 page.
     *
     * The body opens with the status line because the benchmark's transports take a
     * body string, not a response object; `Bootstrap::handle()` reads the status the
     * action set and keeps the pair consistent.
     */
    public function notFoundAction(): string
    {
        $this->response->setStatusCode(404, 'Not Found');

        return '404 Not Found';
    }

    /**
     * GET / — welcome page via a Volt template (no DB).
     *
     * The template must keep the same SECTIONS as every other entrant's home page
     * ("What is measured?" + "Stack"). Until 2026-11-24 this page carried only the
     * first two, so `/` rendered 3402 bytes against Azera's 4976 and the row
     * compared a larger document against a smaller one. See
     * tests/HomeTemplateParityTest.php.
     */
    public function indexAction(): void
    {
        $this->view->setVar('title', self::title('index'));
    }

    /**
     * GET /items — list items, hydrated through Phalcon's ORM.
     */
    public function listAction(): void
    {
        $page = $this->page();

        $count = Item::count();
        $items = Item::find([
            'order'  => 'id ASC',
            'limit'  => self::PAGE_SIZE,
            'offset' => ($page - 1) * self::PAGE_SIZE,
        ]);

        $this->view->setVars([
            'title'      => self::title('list'),
            'baseUrl'    => '/items',
            'items'      => $items,
            'pagination' => self::pagination($page, $count),
        ]);
    }

    /**
     * GET /items-fast — GET /items with model construction removed.
     *
     * The single-variable control: identical COUNT + SELECT, same LIMIT/OFFSET,
     * still through the model query layer — but no per-row object. `/items` minus
     * this is the cost of building rows as objects, with the query held constant.
     *
     * `->toArray()` rather than iterating the Resultset: iteration drives
     * `Resultset\Simple::current()` per row, which is where the cost actually sits.
     * `toArray()` materialises the page in one bulk fetch and returns
     * attribute-keyed arrays, so it removes the per-row object without leaving the
     * ORM. Measured on the seeded page: 1541 us -> 957 us.
     *
     * HYDRATE_ARRAYS / HYDRATE_OBJECTS are NOT usable for this in Phalcon 6.0.0RC4.
     * `Resultset\Simple::current()` is declared `: ModelInterface|Row|null`, but the
     * non-RECORDS branch passes it the array/stdClass that `cloneResultMapHydrate()`
     * returns, so both modes die with a TypeError on the first row. `toArray()` takes
     * a different path (`materialize()`) and is unaffected.
     *
     * WHY THE MODEL QUERY AND NOT `$db->fetchAll()`. This used to issue raw SQL through the
     * DB adapter, which removes the ORM as well as hydration — two variables in a route
     * that exists to vary one. The other six all keep their query layer here: Azera
     * `Item::query()->paginate()->objects()`, Laravel `toBase()`, Symfony
     * `getArrayResult()`, CakePHP `disableHydration()`, Spiral `fetchData()`, CI4
     * `getResultObject()`. Measured on the bench VM this route cost 67 us via raw SQL and
     * 163 us through the model query, so the shortcut was hiding a 2.4x gap.
     *
     * The template is the SHARED `list.volt`: the rows are cast to `stdClass` so
     * they expose `->id` / `->title` / `->created_at`, which is what Volt compiles
     * `item.id` to. Volt never falls back to array access, so handing it bare
     * arrays would force a second template that rendered the same markup — a file
     * with no measurement in it. See tests/HydrationContractTest.php.
     */
    public function listFastAction(): void
    {
        $page = $this->page();

        $count = Item::count();

        // Bulk materialisation, then a universal cast: `stdClass` exposes
        // ->id / ->title / ->created_at, so the SHARED list.volt renders these rows
        // unchanged. That is why there is no second template for this route.
        $items = array_map(
            static fn(array $row): object => (object) $row,
            Item::query()
                ->columns(['id', 'title', 'created_at'])
                ->orderBy('id ASC')
                ->limit(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE)
                ->execute()
                ->toArray()
        );

        // The template is chosen HERE, not by the action name. Phalcon resolves
        // `listFastAction` to `views/bench/listFast.volt`, and deleting that file
        // does NOT make it fall back to `list.volt` — the body render just fails
        // quietly and the page comes back with an empty content div. Picking
        // `list` explicitly is what lets this route share the template instead of
        // duplicating it.
        $this->view->pick('bench/list');

        $this->view->setVars([
            'title'      => self::title('listFast'),
            'baseUrl'    => '/items-fast',
            'items'      => $items,
            'pagination' => self::pagination($page, $count),
        ]);
    }

    /**
     * GET /items/{id} — a single item through the ORM.
     *
     * Returns a string only for the not-found path: a returned string becomes the
     * response body verbatim, which is how a missing row answers without a
     * template. The success path sets view vars and returns nothing, so the view
     * renders `bench/show.volt`.
     */
    public function showAction(): ?string
    {
        $item = Item::findFirst([
            'conditions' => 'id = :id:',
            'bind'       => ['id' => (int) ($this->dispatcher->getParam('id'))],
        ]);

        // Returning a string short-circuits rendering and becomes the body, which
        // is how a missing row answers 404 without a template. `show.volt` is the
        // view for the success path only.
        if ($item === null) {
            return 'Not Found';
        }

        $this->view->setVars([
            'title' => self::title('show', $item),
            'item'  => $item,
            'flash' => '',
        ]);

        return null;
    }

    /**
     * POST /items — upsert the ORM sentinel and render the detail template with
     * a flash banner.
     *
     * Fixed id keeps the row count stable across a run, the same upsert
     * contract every other app implements: load-then-save means an existing row
     * is an UPDATE and a missing one an INSERT, so the find result is also what
     * labels the flash.
     */
    public function createAction(): void
    {
        $now = \date('Y-m-d H:i:s') . ' #' . \random_int(1000, 9999);

        $item = Item::findFirst([
            'conditions' => 'id = :id:',
            'bind'       => ['id' => self::SENTINEL_ORM_ID],
        ]);

        if ($item === null) {
            $item = new Item();
            $item->id = self::SENTINEL_ORM_ID;
        }

        $item->title      = 'Created Item ' . $now;
        $item->created_at = $now;
        $item->save();

        $this->view->setVars([
            'title' => self::title('create', $item),
            'item'  => $item,
            'flash' => 'saved',
        ]);
    }

    /**
     * GET /items-qb — the same page through the query builder, no hydration.
     *
     * The builder is `Phalcon\DataMapper\Query\Select`, Phalcon 6's raw SQL
     * layer: `columns()/from()/orderBy()/limit()/offset()` compose a statement
     * and `perform()` runs it, so this route measures SQL construction with no
     * model in it. That is the "query builder, not ORM" arm the other apps
     * compare against — `Mvc\Model\Query\Builder` is PHQL and refuses a literal
     * table name (`Model 'items' could not be loaded`), so it cannot express
     * this route at all.
     *
     * This used to hand-write the SQL and run it through the Db adapter, which
     * is "raw SQL", not a builder: the string was already assembled before the
     * framework saw it, so the row measured string concatenation rather than
     * what the other entrants' builders do.
     */
    public function listQbAction(): void
    {
        $page = $this->page();

        $factory = $this->queryFactory();
        $db      = $this->builderConnection();

        $count = (int) $factory->newSelect($db)
            ->columns(['COUNT(*) AS c'])
            ->from('items')
            ->perform()
            ->fetchColumn(0);

        $rows = $factory->newSelect($db)
            ->columns(['id', 'title', 'created_at'])
            ->from('items')
            ->orderBy('id ASC')
            ->limit(self::PAGE_SIZE)
            ->offset(($page - 1) * self::PAGE_SIZE)
            ->perform()
            ->fetchAll(\PDO::FETCH_OBJ);

        // Plain objects, the same terminal the `-fast` route uses: the query
        // builder arm is the "no model, no hydration" comparison.
        $this->view->setVars([
            'title'      => self::title('listQb'),
            'baseUrl'    => '/items-qb',
            'items'      => $rows,
            'pagination' => self::pagination($page, $count),
        ]);
    }

    /**
     * GET /items-qb/{id} — a single item through the query builder.
     */
    public function showQbAction(): ?string
    {
        $row = $this->queryFactory()
            ->newSelect($this->builderConnection())
            ->columns(['id', 'title', 'created_at'])
            ->from('items')
            ->where('id = :id')
            ->bindValue('id', (int) ($this->dispatcher->getParam('id')))
            ->perform()
            ->fetch(\PDO::FETCH_OBJ);

        if ($row === false) {
            return 'Not Found';
        }

        $this->view->setVars([
            'title' => self::title('showQb', $row),
            'item'  => $row,
            'flash' => '',
        ]);

        return null;
    }

    /**
     * POST /items-qb — write the query-builder sentinel, no ORM involved.
     *
     * TWO statements, because Phalcon's DataMapper has no upsert: `newSelect`,
     * then `newUpdate` or `newInsert`. Every other entrant resolves this in ONE
     * statement (`ON CONFLICT ... DO UPDATE`, `upsert()`, or an `epilog` -- see each
     * app's QB write action), so this row measures a genuine capability gap in
     * Phalcon's builder rather than a difference the harness invented.
     *
     * The SELECT is the reason the gap is visible at all: it is load-then-save,
     * which is what a caller must write when the builder offers no atomic
     * insert-or-update. It also carries the race that an upsert would not, which
     * is the honest shape to measure — not a defect introduced here.
     */
    public function createQbAction(): void
    {
        $now     = \date('Y-m-d H:i:s') . ' #' . \random_int(1000, 9999);
        $factory = $this->queryFactory();
        $db      = $this->builderConnection();

        $existed = $factory->newSelect($db)
            ->columns(['id'])
            ->from('items')
            ->where('id = :id')
            ->bindValue('id', self::SENTINEL_QB_ID)
            ->perform()
            ->fetch(\PDO::FETCH_OBJ) !== false;

        if ($existed) {
            $factory->newUpdate($db)
                ->from('items')
                ->columns(['title' => 'Updated QB Item ' . $now, 'created_at' => $now])
                ->where('id = :id')
                ->bindValue('id', self::SENTINEL_QB_ID)
                ->perform();
        } else {
            $factory->newInsert($db)
                ->into('items')
                ->columns([
                    'id'         => self::SENTINEL_QB_ID,
                    'title'      => 'Created QB Item ' . $now,
                    'created_at' => $now,
                ])
                ->perform();
        }

        // The row the template renders, built once: the title names it and the
        // view shows it, so the two cannot drift apart.
        $item = (object) [
            'id'         => self::SENTINEL_QB_ID,
            'title'      => ($existed ? 'Updated QB Item ' : 'Created QB Item ') . $now,
            'created_at' => $now,
        ];

        $this->view->setVars([
            'title' => self::title('createQb', $item),
            'item'  => $item,
            'flash' => 'saved',
        ]);
    }

    /**
     * Filler-route body, never dispatched by the benchmark.
     */
    public function fillerAction(): string
    {
        return 'filler';
    }

    // --- helpers -------------------------------------------------------------

    /**
     * The `?page=N` argument, read the way a Phalcon controller reads it.
     *
     * `Phalcon\Http\Request::getQuery()` reads `$_GET`, which `Bootstrap::handle()`
     * publishes per request from the URI it was handed.
     */
    private function page(): int
    {
        return (int) ($this->request->getQuery('page') ?? 1);
    }

    private function builderConnection(): DataMapperConnection
    {
        return $this->getDI()->getShared('dbBuilder');
    }

    private function queryFactory(): QueryFactory
    {
        return $this->getDI()->getShared('dbQueryFactory');
    }

    /**
     * Page title for an action.
     *
     * Keyed by the DISPATCHER's action name — `index`, `list`, `listFast`, … — because
     * that is both what selects `bench/<action>.volt` and what the old
     * template-keyed version had to be kept in sync with by hand. `list` and
     * `listFast` share "Items", and all four detail actions share "Item", so the
     * rendered pages stay byte-comparable with the other six apps.
     *
     * The DETAIL actions are named after the row they are showing — "Item 999997"
     * — because that is what the other six do and it is the one piece of the page
     * that says which row this is. `create`/`createQb` used to fall through to
     * `ucfirst()` and title the page "Create" / "CreateQb"; on those two actions
     * the row is the sentinel the action just wrote, so it is read from `$item`
     * rather than from the dispatcher, which carries no id on a POST.
     */
    private static function title(string $action, object|null $item = null): string
    {
        if ($item !== null && isset($item->id)) {
            return 'Item ' . $item->id;
        }

        return match ($action) {
            'index'                      => 'Welcome',
            'list', 'listFast', 'listQb' => 'Items',
            default                      => 'Item',
        };
    }

    /**
     * Pagination block shared with the templates — same shape every other app
     * hands its view, so the rendered page is comparable line for line.
     *
     * @return array<string,int|bool>
     */
    private static function pagination(int $page, int $totalItems): array
    {
        $lastPage = max(1, (int) ceil($totalItems / self::PAGE_SIZE));
        $first    = ($page - 1) * self::PAGE_SIZE + 1;
        $last     = min($totalItems, $page * self::PAGE_SIZE);

        return [
            'currentPage'  => $page,
            'lastPage'     => $lastPage,
            'previousPage' => max(1, $page - 1),
            'nextPage'     => min($lastPage, $page + 1),
            'totalItems'   => $totalItems,
            'firstItem'    => $totalItems > 0 ? $first : 0,
            'lastItem'     => $totalItems > 0 ? $last : 0,
            'hasPrevious'  => $page > 1,
            'hasNext'      => $page < $lastPage,
        ];
    }
}
