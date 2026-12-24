<?php

namespace Tests\Feature;

use App\Models\Fine;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Circulation: returning a book (CIR2, CIR3, no double return).
 *
 * Runs only on a throw-away test database (name ending in "_test"), never on Neon:
 *   DB_DATABASE=lms_test php artisan test --filter=ReturnBookTest
 */
class ReturnBookTest extends TestCase
{
    use DatabaseTransactions;

    private User $librarianUser;
    private User $memberUser;
    private int $librarianId;
    private int $bookId;
    private int $copyId;
    private int $borrowId;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.' . config('database.default') . '.database');
        if (! str_ends_with($db, '_test')) {
            $this->markTestSkipped("Refusing to run on database '{$db}': use a *_test database.");
        }

        $roles = [];
        foreach (['librarian', 'member'] as $name) {
            $roles[$name] = DB::table('roles')->where('name', $name)->value('id')
                ?? DB::table('roles')->insertGetId(['name' => $name]);
        }

        $this->librarianUser = User::forceCreate(['name' => 'Test Librarian', 'email' => 'lib-return@test.local', 'password' => bcrypt('x'), 'role_id' => $roles['librarian'], 'status' => 'active']);
        $this->memberUser = User::forceCreate(['name' => 'Test Member', 'email' => 'mem-return@test.local', 'password' => bcrypt('x'), 'role_id' => $roles['member'], 'status' => 'active']);
        $this->librarianId = DB::table('librarians')->insertGetId(['user_id' => $this->librarianUser->id, 'employee_id' => 'T-LIB-RET']);

        $memberId = DB::table('members')->insertGetId(['user_id' => $this->memberUser->id, 'membership_no' => 'T-RET-1']);
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Test']);
        $this->bookId = DB::table('books')->insertGetId(['title' => 'Test Book', 'author' => 'Nobody', 'category_id' => $categoryId, 'available_qty' => 0]);
        $this->copyId = DB::table('book_copies')->insertGetId(['book_id' => $this->bookId, 'barcode' => 'TEST-RET-1', 'status' => 'borrowed']);
        $this->borrowId = DB::table('borrow_transactions')->insertGetId([
            'book_copy_id' => $this->copyId, 'member_id' => $memberId, 'status' => 'borrowed',
            'borrow_date' => now()->subDays(3)->toDateString(), 'due_date' => now()->addDays(11)->toDateString(),
        ]);
    }

    private function returnBook(array $body = [])
    {
        return $this->actingAs($this->librarianUser, 'sanctum')->postJson("/api/borrows/{$this->borrowId}/return", $body);
    }

    public function test_return_records_who_took_the_book_back(): void
    {
        $this->returnBook()->assertOk();

        $this->assertSame($this->librarianId, (int) DB::table('borrow_transactions')->where('id', $this->borrowId)->value('returned_by'));
        $this->assertSame('available', DB::table('book_copies')->where('id', $this->copyId)->value('status'));
        $this->assertSame(1, (int) DB::table('books')->where('id', $this->bookId)->value('available_qty'));
    }

    public function test_a_second_return_is_refused_and_changes_nothing(): void
    {
        $this->returnBook(['condition' => 'damaged', 'damage_fee' => 5000])->assertOk();
        $this->returnBook(['condition' => 'damaged', 'damage_fee' => 5000])->assertStatus(422);

        $this->assertSame(1, Fine::where('borrow_id', $this->borrowId)->where('reason', 'damaged')->count(), 'damage fine charged once');
        $this->assertSame(0, (int) DB::table('books')->where('id', $this->bookId)->value('available_qty'), 'damaged copy is not put back on the shelf');
    }

    public function test_fine_notification_uses_the_members_language(): void
    {
        DB::table('user_preferences')->insert(['user_id' => $this->memberUser->id, 'language' => 'en']);

        $this->withHeader('X-Locale', 'km')->returnBook(['condition' => 'damaged', 'damage_fee' => 5000])->assertOk();

        $note = Notification::where('user_id', $this->memberUser->id)->where('type', 'fine')->latest('id')->firstOrFail();
        $this->assertSame('You have a new fine', $note->title, 'member chose English, librarian uses Khmer');
        $this->assertStringContainsString('5,000៛', $note->message);
    }
}
