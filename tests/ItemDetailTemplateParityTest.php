<?php

declare(strict_types=1);

namespace AzeraCompetition\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every entrant's item-DETAIL page must carry the same rows, and name the row in
 * its title.
 *
 * Why this is a rule and not a preference. `POST /items-qb` renders ONE item and
 * sits directly beside `GET /items-qb`, which renders TWENTY — the pair is read as
 * "the same page, one row instead of twenty". On 2026-11-26 Phalcon's was not the
 * same page: its four detail templates were byte-identical to each other
 * (`sha256 83ED42E8…`) and rendered `#, Title, Created` where all six others
 * rendered `ID, Title, Created, Status` plus a `Pinned/Featured/Standard` badge,
 * and titled the page `Create` / `CreateQb` instead of `Item 999997`.
 *
 * That is the same failure `HomeTemplateParityTest` exists for: a page that
 * renders less work while occupying a comparable row. Measured on the bench VM the
 * missing row is worth under 1 us — it did NOT decide the row's winner — but the
 * asymmetry is invisible in the results table, which is the actual problem: a
 * reader cannot see that the two pages differ, and neither can a reviewer of the
 * source unless they open all seven templates.
 *
 * WHAT IS ASSERTED is the header set and the presence of the badge conditional, not
 * byte equality. Each entrant writes its own copy in its own engine; the ROWS are
 * what must agree.
 */
final class ItemDetailTemplateParityTest extends TestCase
{
    private static function repoRoot(): string
    {
        return str_replace('\\', '/', dirname(__DIR__));
    }

    /**
     * The templates each app renders for its four detail actions.
     *
     * Named per app because there is no convention across seven frameworks: Cake
     * derives the file from the controller and action name, Phalcon from
     * `<controller>/<action>.volt`, and the rest from the controller's own render
     * call. Both of Cake's are listed because `POST /items` and `POST /items-qb`
     * render `show` and `show_qb` respectively.
     *
     * @return array<string,list<string>> absolute template paths
     */
    private static function detailTemplates(): array
    {
        $root = self::repoRoot();

        return [
            // GET /items/{id}, POST /items, GET /items-qb/{id}, POST /items-qb —
            // all four render items/show.
            'azera'       => ["{$root}/apps/azera/Views/items/show.clarity.html"],
            'laravel'     => ["{$root}/apps/laravel/resources/views/item.blade.php"],
            'symfony'     => ["{$root}/apps/symfony/templates/item.html.twig"],
            'spiral'      => ["{$root}/apps/spiral/views/item.dark.php"],
            'codeigniter' => ["{$root}/apps/codeigniter/Views/item.php"],
            'cakephp'     => ["{$root}/apps/cakephp/templates/Bench/show.php",
                              "{$root}/apps/cakephp/templates/Bench/show_qb.php"],
            'phalcon'     => ["{$root}/apps/phalcon/views/bench/show.volt",
                              "{$root}/apps/phalcon/views/bench/showQb.volt",
                              "{$root}/apps/phalcon/views/bench/create.volt",
                              "{$root}/apps/phalcon/views/bench/createQb.volt"],
        ];
    }

    /**
     * The rows the detail page carries, in order.
     *
     * `Status` is the one that went missing. It is not decoration: it is a
     * conditional over the row's id, so it is the only part of the detail page whose
     * work depends on the value being rendered, and it is what makes the detail page
     * the same document as the list page's last column.
     *
     * @return list<string>
     */
    private static function requiredRows(): array
    {
        return ['ID', 'Title', 'Created', 'Status'];
    }

    public static function entrantProvider(): array
    {
        return array_map(static fn(string $app): array => [$app], array_keys(self::detailTemplates()));
    }

    /**
     * @param list<string> $paths
     */
    private static function headersOf(string $source): array
    {
        // `<th>…</th>` in both engine spellings: Volt/Blade/Twig/Stempler write the
        // tag plainly, CI4 and Cake echo it, but the TAG is the same in every case
        // (an echo only wraps the inner text), so the tag alone is the right needle.
        preg_match_all('~(?:<th>|<\?=\s*\'<th>\'\s*\?>)(.*?)</th>~s', $source, $m);

        if ($m[1] === []) {
            // CI4/Cake write `<th>ID</th>` literally too; this branch is only for a
            // template that spells the tag inside an echo.
            preg_match_all('~<th>(.*?)</th>~s', $source, $m);
        }

        return array_map(static fn(string $h): string => trim(strip_tags($h)), $m[1]);
    }

    #[DataProvider('entrantProvider')]
    public function testEveryDetailTemplateCarriesTheSameRows(string $app): void
    {
        foreach (self::detailTemplates()[$app] as $path) {
            self::assertFileExists($path, "{$app}: detail template missing at {$path}");

            $headers = self::headersOf((string) file_get_contents($path));

            self::assertSame(
                self::requiredRows(),
                $headers,
                "{$app}: " . basename($path) . ' does not carry the detail page\'s rows. It renders one'
                    . ' item and sits beside GET /items-qb, which renders twenty of the same page — a'
                    . ' template missing a row is doing less work in a row a reader assumes is comparable.'
            );
        }
    }

    /**
     * The badge conditional is present, not just the header.
     *
     * A `<th>Status</th>` with an empty `<td>` would satisfy the header check while
     * rendering nothing, which is the failure mode `TemplatePartialsParityTest`
     * describes for Spiral's orphaned partials: the file looked right and the page
     * did not.
     */
    #[DataProvider('entrantProvider')]
    public function testTheStatusRowRendersTheBadgeConditional(string $app): void
    {
        foreach (self::detailTemplates()[$app] as $path) {
            $source = (string) file_get_contents($path);

            foreach (['Pinned', 'Featured', 'Standard'] as $badge) {
                self::assertStringContainsString(
                    $badge,
                    $source,
                    "{$app}: " . basename($path) . " has a Status row but never renders \"{$badge}\" —"
                        . ' the header promises a row the template does not produce'
                );
            }
        }
    }

    /**
     * The detail page names the row it is showing in its <title>.
     *
     * `GET /items-qb/1` and `POST /items-qb` were titled "CreateQb" / "Create" in
     * Phalcon while the other six said "Item 999997". The title is free to render and
     * it is the one string that identifies which row the page is about.
     *
     * Asserted on the CONTROLLER, because that is where the title is chosen — the
     * template only prints whatever `title` it is handed, so a template check would
     * pass while the page said the wrong thing.
     */
    public function testTheDetailTitleNamesTheRow(): void
    {
        $source = (string) file_get_contents(
            self::repoRoot() . '/apps/phalcon/src/Controller/BenchController.php'
        );

        // Every detail action must pass its row to title(), so the id can be read.
        foreach (['show', 'showQb', 'create', 'createQb'] as $action) {
            self::assertMatchesRegularExpression(
                '~self::title\(\'' . preg_quote($action, '~') . '\',\s*\$(item|row)\)~',
                $source,
                "Phalcon's {$action} action must pass its row to title() — otherwise the page falls"
                    . ' back to a bare label and stops naming the row, unlike the other six'
            );
        }
    }
}
