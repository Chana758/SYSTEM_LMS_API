<?php

namespace Tests\Feature;

use App\Models\Ebook;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Digital library list: search (title + author, any case), newest first,
 * and the sidebar's e-book counts per category.
 *
 * Runs only on a local *_test database (tests/CreatesApplication.php refuses others):
 *   php artisan test --filter=EbookListTest
 */
class EbookListTest extends TestCase
{
    use DatabaseTransactions;

    private int $withEbooks;   // category with 2 e-books (+1 deleted)
    private int $printOnly;    // category with printed books but no e-book
    private array $ebookIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $roleId = DB::table('roles')->where('name', 'member')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'member']);
        Sanctum::actingAs(User::forceCreate([
            'name' => 'Ebook Tester', 'email' => 'ebook-tester@test.local',
            'password' => bcrypt('x'), 'role_id' => $roleId, 'status' => 'active',
        ]));

        $this->withEbooks = DB::table('categories')->insertGetId(['name' => 'ZZ Test E-books']);
        $this->printOnly = DB::table('categories')->insertGetId(['name' => 'ZZ Test Print only']);

        $algo = $this->book('Introduction to Algorithms', 'Thomas H. Cormen', $this->withEbooks);
        $khmer = $this->book('កុលាបប៉ៃលិន', 'ញ៉ុក ថែម', $this->withEbooks);
        $gone = $this->book('Deleted Ebook Book', 'Nobody', $this->withEbooks);
        $this->book('Printed Only', 'Paper Author', $this->printOnly);

        $this->ebookIds['algo'] = $this->ebook($algo);
        $this->ebookIds['khmer'] = $this->ebook($khmer);
        $deleted = $this->ebook($gone);
        Ebook::find($deleted)->delete(); // soft delete: must not be counted or listed
    }

    private function book(string $title, string $author, int $categoryId): int
    {
        static $n = 0;
        $n++;

        return DB::table('books')->insertGetId([
            'title' => $title, 'author' => $author, 'category_id' => $categoryId,
            'isbn' => 'TEST-EB-' . $n . '-' . substr(uniqid(), -6),
        ]);
    }

    private function ebook(int $bookId): int
    {
        return Ebook::create([
            'book_id' => $bookId, 'file_url' => 'ebooks/test.pdf', 'format' => 'pdf',
            'access_type' => 'public', 'license_type' => 'school', 'is_downloadable' => false,
        ])->id;
    }

    private function searchIds(string $search): array
    {
        return collect($this->getJson('/api/ebooks?per_page=100&search=' . urlencode($search))
            ->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_search_ignores_upper_and_lower_case(): void
    {
        $this->assertContains($this->ebookIds['algo'], $this->searchIds('introduction'));
        $this->assertContains($this->ebookIds['algo'], $this->searchIds('ALGORITHMS'));
    }

    public function test_search_matches_the_author_too(): void
    {
        $ids = $this->searchIds('cormen');
        $this->assertContains($this->ebookIds['algo'], $ids);
        $this->assertNotContains($this->ebookIds['khmer'], $ids);
    }

    public function test_search_works_with_part_of_a_khmer_title(): void
    {
        $this->assertContains($this->ebookIds['khmer'], $this->searchIds('ប៉ៃលិន'));
    }

    public function test_percent_sign_is_searched_literally(): void
    {
        $ids = $this->searchIds('%');
        $this->assertNotContains($this->ebookIds['algo'], $ids);
        $this->assertNotContains($this->ebookIds['khmer'], $ids);
    }

    public function test_list_is_sorted_newest_first(): void
    {
        $ids = collect($this->getJson('/api/ebooks?per_page=100')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame(collect($ids)->sortDesc()->values()->all(), $ids);
        $this->assertLessThan(
            array_search($this->ebookIds['algo'], $ids),
            array_search($this->ebookIds['khmer'], $ids),
            'The e-book added last must come first.'
        );
    }

    public function test_categories_count_ebooks_and_hide_empty_ones(): void
    {
        $categories = collect($this->getJson('/api/ebooks/categories')->assertOk()->json())->keyBy('id');

        $this->assertSame(2, $categories[$this->withEbooks]['ebooks_count'], 'Soft-deleted e-books are not counted.');
        $this->assertArrayNotHasKey($this->printOnly, $categories->all(), 'Categories without e-books are hidden.');
        $this->assertTrue($categories->every(fn ($c) => $c['ebooks_count'] > 0));
    }
}
