<?php
/**
 * Azera benchmark controller.
 *
 * Implements the 4 benchmark endpoints using the Azera router/dispatcher,
 * ClarityEngine templates, and the Item model over SQLite.
 */

namespace App\Azera\Controllers;

use App\Azera\Bootstrap;
use App\Azera\Models\Item;
use Azera\AppContext;
use Azera\Core\Controller;
use Azera\Db\Query;
use Azera\Http\Response;

class BenchController extends Controller
{
    private const SENTINEL_ORM_ID = Bootstrap::SENTINEL_ORM_ID;
    private const SENTINEL_QB_ID  = Bootstrap::SENTINEL_QB_ID;
    /**
     * GET /echo — a constant handler through the whole HTTP path.
     *
     * The framework floor: routed and dispatched through the same router, the same
     * two global middlewares and the same controller instantiation as every other
     * endpoint here, then it does nothing but return three bytes. Everything `/`
     * costs above this is template work, and everything this costs above the
     * `hello` app's route-less `/api/hello` is the framework.
     */
    public function echoAction(): Response
    {
        return Response::text('bench');
    }

    /**
     * GET / — welcome page via Clarity template (no DB, just routing + middleware + template render).
     */
    public function indexAction(): Response
    {
        $html = $this->view()->render('home.welcome');
        return Response::html($html);
    }

    /**
     * GET /items — list items via model with pagination + render list template.
     *
     * Accepts ?page=N query parameter (defaults to 1).  Shows 20 items
     * per page with prev/next navigation links.
     */
    public function listAction(): Response
    {
        $page     = (int) AppContext::instance()->request()->query('page', 1);
        $pageSize = 20;

        $paginator = Item::query()->paginate($page, $pageSize);
        $items     = $paginator->entities();

        $html = $this->view()->render('items.list', [
            'baseUrl'    => '/items',
            'items'      => $items,
            'pagination' => [
                'currentPage'  => $paginator->currentPage(),
                'lastPage'     => $paginator->lastPage(),
                'previousPage' => $paginator->previousPage(),
                'nextPage'     => $paginator->nextPage(),
                'totalItems'   => $paginator->totalItems(),
                'firstItem'    => $paginator->firstItem(),
                'lastItem'     => $paginator->lastItem(),
                'hasPrevious'  => $paginator->hasPrevious(),
                'hasNext'      => $paginator->hasNext(),
            ],
        ]);
        return Response::html($html);
    }

    /**
     * GET /items-fast — GET /items with the identity map removed, and nothing else.
     *
     * Identical in every respect to {@see listAction()} except that the page is
     * fetched with `objects()` instead of `entities()`. Verified byte-identical
     * output (`scripts/items-fast-compare.php`), so the difference between the two
     * routes is hydration and only hydration:
     *
     *     Item::query()->paginate()->entities()   identity map, load-time snapshot
     *     Item::query()->paginate()->objects()    plain stdClass rows
     *
     * This exists because GET /items-qb is NOT that comparison: it swaps the model
     * for a literal table name as well, so /items vs /items-qb changes two things
     * at once (hydration AND model resolution). /items vs /items-fast changes one.
     * Measured, the model-resolution half /items-qb bundles in is ~1.8 us of a
     * ~46 us gap, so the two controls agree closely — but only this route states
     * the single-variable comparison directly.
     *
     * Like every other read here it is model-backed, so the Query Builder still
     * resolves `items` through the model's `source()`; what is skipped is
     * hydration: no instantiation, no per-column gate, no Heap entry, no snapshot.
     * The page is read-only, so nothing is lost — see `entities()` vs `objects()`
     * in the framework: the snapshot is what makes `save()` a targeted UPDATE,
     * and no read-only page calls it.
     */
    public function listFastAction(): Response
    {
        $page     = (int) AppContext::instance()->request()->query('page', 1);
        $pageSize = 20;

        $paginator = Item::query()->paginate($page, $pageSize);
        $items     = $paginator->objects();

        $html = $this->view()->render('items.list', [
            'baseUrl'    => '/items-fast',
            'items'      => $items,
            'pagination' => [
                'currentPage'  => $paginator->currentPage(),
                'lastPage'     => $paginator->lastPage(),
                'previousPage' => $paginator->previousPage(),
                'nextPage'     => $paginator->nextPage(),
                'totalItems'   => $paginator->totalItems(),
                'firstItem'    => $paginator->firstItem(),
                'lastItem'     => $paginator->lastItem(),
                'hasPrevious'  => $paginator->hasPrevious(),
                'hasNext'      => $paginator->hasNext(),
            ],
        ]);
        return Response::html($html);
    }

    /**
     * GET /items/{id} — find a single item by id + render single template.
     */
    public function showAction(int $id): Response
    {
        $item = Item::find($id);
        if ($item === null) {
            return Response::text('Not Found', 404);
        }
        $html = $this->view()->render('items.show', [
            'item' => $item,
        ]);
        return Response::html($html);
    }

    /**
     * POST /items — write a sentinel item through the Model ORM, render the
     * item detail template with a flash message.
     *
     * Addresses the fixed Bootstrap::SENTINEL_ORM_ID row so the item count
     * stays stable across benchmark runs. The write itself is a plain ORM
     * write: an INSERT when the row is absent, a diff UPDATE when it is not.
     *
     * Unlike POST /api/items (pure JSON), this renders the show template
     * with an inline flash banner ("created" on INSERT, "updated" after).
     *
     * Shape: load -> mutate -> write, identical in spirit to the other five
     * ORMs (Laravel `find()`+`save()`, Symfony `find()`+`persist()`+`flush()`,
     * Spiral `findByPK()`+`run()`, CakePHP `first()`+`setNew()`+`save()`,
     * Phalcon `findFirst()`+`save()`). The find is not a probe bolted on to
     * choose the flash word: it IS the first half of an ORM write, and the
     * entity it returns both supplies the `created`/`updated` wording and lets
     * the write diff the changed columns.
     *
     * Contrast POST /items-qb below: that row is a BUILDER write, every entrant
     * has a builder-level upsert except Phalcon, so it is one statement for six
     * of seven. Different layer, different optimal shape -- not an inconsistency.
     */
    public function createAction(): Response
    {
        // load -> mutate -> write, the shape the other five ORMs use.
        //
        // This row used to be exists() + Item::upsert(), which was the odd one
        // out twice over: it did no load at all (an upsert resolves itself) and
        // it paid a separate SELECT purely to choose the flash wording. Laravel,
        // Symfony, Spiral, CakePHP and Phalcon all find the entity, mutate it and
        // write it, because that is how an ORM write is written -- so this
        // matches them, and the find result replaces the probe as the flash's
        // source.
        $item    = Item::find(self::SENTINEL_ORM_ID);
        $existed = $item !== null;

        if ($item === null) {
            // A new entity carrying the caller's key. insert() is the explicit
            // form: save() infers INSERT-vs-UPDATE from the identity, so an
            // assigned PK looks like an already-stored row and would emit an
            // UPDATE that matches nothing (zero rows, no error, no write).
            // Every other ORM here says this explicitly too -- CakePHP's
            // setNew(true), and Doctrine's persist() on a fresh entity.
            $item = new Item();
            $item->id         = self::SENTINEL_ORM_ID;
            $item->created_at = date('Y-m-d H:i:s');
        }

        // Per-request unique title, so the write actually happens: a date-only
        // title repeats within the same second, the entity diffs nothing, and
        // the row would measure a no-op read.
        $item->title = 'Created Item ' . date('Y-m-d H:i:s')
            . ' #' . substr(str_replace('.', '', (string) microtime(true)), -6);

        if ($existed) {
            $item->save();          // tracked: diff-UPDATE of the changed column
        } else {
            $item->insert();        // new: INSERT with the pre-assigned key
        }

        $html = $this->view()->render('items.show', [
            'item'  => $item,
            'flash' => 'Item #' . $item->id . ($existed ? ' updated' : ' created') . ' ✓',
        ]);

        return Response::html($html);
    }

    /* -------------------------------------------------------------
     *  QUERY BUILDER ENDPOINTS (no ORM hydration)
     * ----------------------------------------------------- */

    /**
     * GET /items-qb — list items via raw Query Builder with pagination.
     *
     * Same as GET /items but bypasses model hydration — fetches rows
     * directly as arrays via the query builder.  Compares ORM hydration
     * overhead vs raw row fetching.
     */
    public function listQbAction(): Response
    {
        $page     = (int) $this->request()->query('page', 1);
        $pageSize = 20;

        // Table-level Query Builder (Query::raw() = literal table names, no
        // model mapping) — same approach as CI4 table('items') and Spiral's
        // db->select()->from('items'). Paginator returns plain arrays.
        $paginator = Query::raw()->table('items')->paginate($page, $pageSize);
        $items     = $paginator->objects();

        $html = $this->view()->render('items.list', [
            'baseUrl'    => '/items-qb',
            'items'      => $items,
            'pagination' => [
                'currentPage'  => $paginator->currentPage(),
                'lastPage'     => $paginator->lastPage(),
                'previousPage' => $paginator->previousPage(),
                'nextPage'     => $paginator->nextPage(),
                'totalItems'   => $paginator->totalItems(),
                'firstItem'    => $paginator->firstItem(),
                'lastItem'     => $paginator->lastItem(),
                'hasPrevious'  => $paginator->hasPrevious(),
                'hasNext'      => $paginator->hasNext(),
            ],
        ]);
        return Response::html($html);
    }

    /**
     * GET /items-qb/{id} — find a single item by id via raw Query Builder.
     *
     * Same as GET /items/{id} but uses the query builder directly instead
     * of Item::find().  No model instantiation or hydration.
     */
    public function showQbAction(int $id): Response
    {
        // Table-level query builder — returns a stdClass, not a model.
        $row = Query::raw()->table('items')->where('id', $id)->select()->fetchObject();
        if ($row === null) {
            return Response::text('Not Found', 404);
        }
        $html = $this->view()->render('items.show', [
            'item' => $row,
        ]);
        return Response::html($html);
    }

    /**
     * POST /items-qb — upsert a sentinel item via the table-level Query
     * Builder (Query::raw() = literal table names, no model mapping or
     * hydration). POST /items (ORM) vs POST /items-qb (QB) gives a clean
     * ORM-vs-builder write comparison on the same method.
     *
     * Same render treatment as POST /items: detail template + flash, so
     * the two HTML write endpoints stay symmetric (POST /api/items remains
     * the pure JSON write measurement).
     *
     * ONE statement. `ON CONFLICT ("id") DO UPDATE` resolves insert vs update
     * inside the engine, so a preceding exists() would answer a question the
     * write already answers -- and its answer was only ever used for the flash
     * string. Every entrant with a native upsert now does the same; Phalcon,
     * whose DataMapper has none, pays the two-statement load-then-save shape
     * and says so in its own docblock.
     */
    public function createQbAction(): Response
    {
        $title      = 'Created Item ' . date('Y-m-d H:i:s') . ' #' . random_int(1000, 9999);
        $created_at = date('Y-m-d H:i:s');

        // ONE statement, no probe. `ON CONFLICT DO UPDATE` resolves insert vs
        // update inside the engine, so a preceding SELECT would answer a question
        // the write already answers -- and the answer was only ever used for the
        // flash string. See the QB write docblock.
        Query::raw()
            ->table('items')
            ->conflict(['id'])
            ->upsert([
                'id'         => self::SENTINEL_QB_ID,
                'title'      => $title,
                'created_at' => $created_at,
            ]);

        $html = $this->view()->render('items.show', [
            'item' => (object) [
                'id'         => self::SENTINEL_QB_ID,
                'title'      => $title,
                'created_at' => $created_at,
            ],
            'flash' => 'Item #' . self::SENTINEL_QB_ID . ' saved ✓',
        ]);

        return Response::html($html);
    }
}