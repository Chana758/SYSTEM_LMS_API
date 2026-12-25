<?php

namespace Tests\Feature;

use App\Models\Ebook;
use App\Models\EbookPass;
use App\Models\EbookPlan;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * B8.3 e-book pass: who reads paid e-books, what a pass costs, and what happens when the
 * bank confirms (once, twice, wrong amount). The bank is faked: no real money, no Bakong.
 *
 * Runs only on a local *_test database (tests/CreatesApplication.php refuses others),
 * never on lms_team:
 *   php artisan test --filter=EbookPassTest
 */
class EbookPassTest extends TestCase
{
    use DatabaseTransactions;

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    private const REFUND_TITLE = '⚠️ ទទួលប្រាក់ KHQR ពីរដង — ត្រូវសងវិញ';
    private const PAID_TITLE = 'បានទទួលប្រាក់តាម KHQR';

    private array $roles = [];
    private int $bookId;
    private EbookPlan $plan;
    private object $bank;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00'));

        config(['services.telegram.staff_chat_id' => '']); // staff alerts stay in the bell, no Telegram

        // A fake bank: a QR is "paid" once the test says so, with the amount the test chooses
        $this->bank = new class implements PaymentGateway {
            public array $paid = [];

            public function name(): string
            {
                return 'testbank';
            }

            public function currencies(): array
            {
                return ['KHR'];
            }

            public function createQr(Payment $payment, array $customer = []): array
            {
                return ['qr_string' => 'TEST|' . $payment->tran_id, 'qr_image' => null, 'deeplink' => null, 'raw' => ['test' => true]];
            }

            public function checkStatus(Payment $payment): array
            {
                $amount = $this->paid[$payment->tran_id] ?? null;

                return [
                    'status'   => $amount === null ? 'pending' : 'paid',
                    'amount'   => $amount,
                    'currency' => $payment->currency,
                    'apv'      => $amount === null ? null : 'APV-TEST',
                    'raw'      => ['test' => true],
                ];
            }
        };
        $this->app->instance(PaymentService::class, new PaymentService($this->bank));

        foreach (['admin', 'librarian', 'member'] as $name) {
            $this->roles[$name] = DB::table('roles')->where('name', $name)->value('id')
                ?? DB::table('roles')->insertGetId(['name' => $name]);
        }

        $categoryId = DB::table('categories')->insertGetId(['name' => 'ZZ Test Pass']);
        $this->bookId = DB::table('books')->insertGetId([
            'title' => 'Paid Test Book', 'author' => 'Tester',
            'category_id' => $categoryId, 'isbn' => 'TEST-PASS-' . substr(uniqid(), -6),
        ]);

        $this->plan = EbookPlan::updateOrCreate(['months' => 1], [
            'price_public_khr' => 8000, 'price_school_khr' => 4000, 'is_active' => true,
        ]);

        Setting::set('ebook_school_free', true, 'boolean', 'ebook_settings');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers -------------------------------------------------------------------------

    private function user(?string $role = 'member', string $status = 'active'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate([
            'name' => "Pass Tester {$n}", 'email' => "pass-tester-{$n}-" . uniqid() . '@test.local',
            'password' => bcrypt('x'), 'role_id' => $role ? $this->roles[$role] : null, 'status' => $status,
        ]);
    }

    /** A member record. verified=false is a self sign-up not yet checked at the desk. */
    private function member(User $user, string $type = 'student', bool $verified = true, ?string $expiry = '2027-12-31'): User
    {
        DB::table('members')->insert([
            'user_id'            => $user->id,
            'membership_no'      => 'TP-' . $user->id . '-' . substr(uniqid(), -5),
            'membership_type'    => $type,
            'source'             => $verified ? 'import' : 'register',
            'borrow_verified_at' => null,
            'expiry_date'        => $expiry,
            'status'             => 'active',
        ]);

        return $user->fresh();
    }

    private function ebook(bool $paid = true, array $attributes = []): Ebook
    {
        Storage::disk('local')->put('ebooks/pass-test.pdf', self::PDF);

        return Ebook::create($attributes + [
            'book_id' => $this->bookId, 'file_url' => 'ebooks/pass-test.pdf', 'format' => 'pdf',
            'access_type' => 'public', 'license_type' => 'licensed', 'is_downloadable' => false,
            'is_paid' => $paid,
        ]);
    }

    private function givePass(User $user, Carbon $start, Carbon $end): EbookPass
    {
        return EbookPass::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'months' => 1, 'amount_khr' => 8000,
            'status' => EbookPass::ACTIVE, 'starts_at' => $start, 'ends_at' => $end,
        ]);
    }

    /** Buy the test plan as $user; returns the payment row. */
    private function buy(User $user, array $extra = []): Payment
    {
        Sanctum::actingAs($user);
        $response = $this->postJson("/api/ebook-plans/{$this->plan->id}/khqr", $extra)->assertCreated();

        return Payment::findOrFail($response->json('id'));
    }

    /** The bank reports the QR as paid (with the right amount unless told otherwise), and we check. */
    private function pay(Payment $payment, ?float $amount = null): Payment
    {
        $this->bank->paid[$payment->tran_id] = $amount ?? (float) $payment->amount;

        return app(PaymentService::class)->refresh($payment->fresh(), force: true, includeExpired: true);
    }

    private function passOf(Payment $payment): EbookPass
    {
        return EbookPass::findOrFail($payment->payable_id);
    }

    // ---- who can read --------------------------------------------------------------------

    public function test_admin_and_librarian_read_a_paid_book_without_a_pass(): void
    {
        $ebook = $this->ebook();

        foreach (['admin', 'librarian'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson("/api/ebooks/{$ebook->id}/file")->assertOk();
            $this->getJson("/api/ebooks/{$ebook->id}")->assertOk()->assertJsonPath('can_read', true);
        }

    }

    public function test_free_book_keeps_todays_rules(): void
    {
        $ebook = $this->ebook(false, ['license_type' => 'school']);

        Sanctum::actingAs($this->user());
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertOk();
        $this->getJson("/api/ebooks/{$ebook->id}")->assertJsonPath('can_read', true);

        Sanctum::actingAs($this->user('member', 'suspended'));
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertForbidden()->assertJsonPath('code', 'EBOOK_FORBIDDEN');
    }

    public function test_paid_book_without_a_pass_shows_details_but_not_the_file(): void
    {
        $ebook = $this->ebook();
        Sanctum::actingAs($this->user());

        $this->getJson("/api/ebooks/{$ebook->id}")->assertOk()
            ->assertJsonPath('can_read', false)
            ->assertJsonPath('can_download', false)
            ->assertJsonPath('book.title', 'Paid Test Book');

        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertStatus(402)->assertJsonPath('code', 'EBOOK_PASS_REQUIRED');
        $this->getJson("/api/ebooks/{$ebook->id}/progress")->assertStatus(402);
        $this->putJson("/api/ebooks/{$ebook->id}/progress", ['last_page' => 2, 'percentage' => 5])->assertStatus(402);
        $this->postJson("/api/ebooks/{$ebook->id}/download")->assertStatus(402);
    }

    public function test_active_pass_opens_paid_books(): void
    {
        $ebook = $this->ebook();
        $user = $this->user();
        $this->givePass($user, now()->subDay(), now()->addDays(29));

        Sanctum::actingAs($user);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertOk();
        $this->putJson("/api/ebooks/{$ebook->id}/progress", ['last_page' => 2, 'percentage' => 5])->assertOk();
        $this->getJson("/api/ebooks/{$ebook->id}")->assertJsonPath('can_read', true);
    }

    public function test_expired_pass_and_not_yet_started_pass_do_not_open_paid_books(): void
    {
        $ebook = $this->ebook();

        $expired = $this->user();
        $this->givePass($expired, now()->subMonths(2), now()->subDay());
        Sanctum::actingAs($expired);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertStatus(402);

        $future = $this->user();
        $this->givePass($future, now()->addDay(), now()->addMonth());
        Sanctum::actingAs($future);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertStatus(402);
    }

    public function test_verified_student_reads_free_and_cannot_buy_a_pass(): void
    {
        $ebook = $this->ebook();
        $student = $this->member($this->user(), 'student', verified: true);

        Sanctum::actingAs($student);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertOk();
        $this->getJson('/api/ebook-plans')->assertJsonPath('free_for_me', true);

        $this->postJson("/api/ebook-plans/{$this->plan->id}/khqr")
            ->assertUnprocessable()->assertJsonValidationErrors('pass');
        $this->assertSame(0, EbookPass::where('user_id', $student->id)->count());
    }

    public function test_unverified_student_pays_the_public_price(): void
    {
        $ebook = $this->ebook();
        $student = $this->member($this->user(), 'student', verified: false);

        Sanctum::actingAs($student);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertStatus(402);
        $this->getJson('/api/ebook-plans')->assertJsonPath('plans.0.tier', 'public');

        $payment = $this->buy($student);
        $this->assertEquals(8000, $payment->amount_khr);

        // A verified student whose membership has expired also pays the public price
        $expired = $this->member($this->user(), 'student', verified: true, expiry: '2026-01-01');
        $this->assertEquals(8000, $this->buy($expired)->amount_khr);
    }

    public function test_school_price_when_school_free_is_off(): void
    {
        Setting::set('ebook_school_free', false, 'boolean', 'ebook_settings');
        $ebook = $this->ebook();
        $teacher = $this->member($this->user(), 'teacher', verified: true);

        Sanctum::actingAs($teacher);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertStatus(402);

        $payment = $this->buy($teacher);
        $this->assertEquals(4000, $payment->amount_khr);
        $this->assertSame(4000, $this->passOf($payment)->amount_khr);
    }

    // ---- paying --------------------------------------------------------------------------

    public function test_paying_activates_the_pass_and_opens_paid_books(): void
    {
        $ebook = $this->ebook();
        $user = $this->user();

        $payment = $this->pay($this->buy($user));
        $pass = $this->passOf($payment);

        $this->assertSame(Payment::PAID, $payment->status);
        $this->assertSame(EbookPass::ACTIVE, $pass->status);
        $this->assertSame('2026-12-25 10:00:00', $pass->starts_at->toDateTimeString());
        $this->assertSame('2027-01-25 10:00:00', $pass->ends_at->toDateTimeString());

        Sanctum::actingAs($user);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertOk();
    }

    public function test_renewing_early_starts_after_the_latest_of_all_active_passes(): void
    {
        $user = $this->user();
        $this->givePass($user, now()->subDays(5), now()->addDays(10));
        $future = $this->givePass($user, now()->addDays(10), now()->addDays(40)); // bought early before

        $pass = $this->passOf($this->pay($this->buy($user)));

        $this->assertSame($future->ends_at->toDateTimeString(), $pass->starts_at->toDateTimeString());
        $this->assertSame($future->ends_at->copy()->addMonthsNoOverflow(1)->toDateTimeString(), $pass->ends_at->toDateTimeString());
    }

    public function test_renewing_twice_early_loses_no_months_and_never_overlaps(): void
    {
        $user = $this->user();
        $first = $this->givePass($user, now()->subDays(20), now()->addDays(10));

        $second = $this->passOf($this->pay($this->buy($user)));
        $third = $this->passOf($this->pay($this->buy($user)));

        $this->assertNotSame($second->id, $third->id);
        $this->assertSame($first->ends_at->toDateTimeString(), $second->starts_at->toDateTimeString());
        $this->assertSame($second->ends_at->toDateTimeString(), $third->starts_at->toDateTimeString());
        $this->assertSame(
            $first->ends_at->copy()->addMonthsNoOverflow(1)->addMonthsNoOverflow(1)->toDateTimeString(),
            $third->ends_at->toDateTimeString()
        );

        Sanctum::actingAs($user);
        $this->getJson('/api/my-ebook-pass')->assertOk()->assertJsonCount(2, 'upcoming');
    }

    public function test_a_repeated_bank_check_does_not_add_months_twice(): void
    {
        $user = $this->user();
        $payment = $this->pay($this->buy($user));
        $endsAt = $this->passOf($payment)->ends_at->toDateTimeString();

        $this->pay($payment);
        $this->pay($payment);

        $this->assertSame($endsAt, $this->passOf($payment)->ends_at->toDateTimeString());
        $this->assertSame(1, EbookPass::where('user_id', $user->id)->where('status', EbookPass::ACTIVE)->count());
        $this->assertSame(1, Notification::where('user_id', $user->id)->where('title', __('payments.NOTIFY_PASS_TITLE'))->count());
    }

    public function test_a_wrong_amount_does_not_activate_the_pass(): void
    {
        $ebook = $this->ebook();
        $user = $this->user();
        $payment = $this->buy($user);

        $payment = $this->pay($payment, (float) $payment->amount - 1000);

        $this->assertSame(Payment::FAILED, $payment->status);
        $this->assertSame(EbookPass::PENDING, $this->passOf($payment)->status);

        Sanctum::actingAs($user);
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertStatus(402);
    }

    public function test_two_qr_codes_paid_for_one_pass_alerts_staff_to_refund(): void
    {
        $admin = $this->user('admin');
        $user = $this->user();

        $firstQr = $this->buy($user);
        $firstQr->update(['expires_at' => now()->subMinute()]); // member asked for a new QR
        $secondQr = $this->buy($user);

        $this->assertNotSame($firstQr->id, $secondQr->id);
        $this->assertSame($firstQr->payable_id, $secondQr->payable_id); // same pending pass reused

        $this->pay($firstQr);
        $endsAt = $this->passOf($firstQr)->ends_at->toDateTimeString();

        $this->assertSame(Payment::PAID, $this->pay($secondQr)->status);
        $this->assertSame($endsAt, $this->passOf($secondQr)->ends_at->toDateTimeString());

        $alerts = Notification::where('user_id', $admin->id)->where('type', 'payment');
        $this->assertSame(1, (clone $alerts)->where('title', self::PAID_TITLE)->where('message', 'like', "%{$firstQr->tran_id}%")->count());
        $refund = (clone $alerts)->where('title', self::REFUND_TITLE)->where('message', 'like', "%{$secondQr->tran_id}%")->first();
        $this->assertNotNull($refund);
        $this->assertStringContainsString('e-book pass', $refund->message);

        // The member is told once that months were added, and once that staff will refund
        $this->assertSame(1, Notification::where('user_id', $user->id)->where('title', __('payments.NOTIFY_PASS_TITLE'))->count());
        $this->assertSame(1, Notification::where('user_id', $user->id)->where('title', __('payments.NOTIFY_PASS_DUPLICATE_TITLE'))->count());
    }

    public function test_price_sent_by_the_user_is_ignored(): void
    {
        $user = $this->user();

        $payment = $this->buy($user, ['amount' => 100, 'amount_khr' => 100, 'price_khr' => 100, 'months' => 12]);

        $this->assertEquals(8000, $payment->amount_khr);
        $this->assertSame(8000, $this->passOf($payment)->amount_khr);
        $this->assertSame(1, $this->passOf($payment)->months);

        // Buying again before paying reuses the same pending pass
        $this->assertSame($payment->payable_id, $this->buy($user)->payable_id);
    }

    public function test_only_active_accounts_can_buy_and_inactive_plans_are_refused(): void
    {
        Sanctum::actingAs($this->user('member', 'pending'));
        $this->postJson("/api/ebook-plans/{$this->plan->id}/khqr")
            ->assertUnprocessable()->assertJsonValidationErrors('pass');

        $this->plan->update(['is_active' => false]);
        Sanctum::actingAs($this->user());
        $this->postJson("/api/ebook-plans/{$this->plan->id}/khqr")
            ->assertUnprocessable()->assertJsonValidationErrors('plan');
    }

    // ---- downloads -----------------------------------------------------------------------

    public function test_a_paid_book_cannot_be_downloaded_by_a_pass_holder_or_an_admin(): void
    {
        $ebook = $this->ebook(true, ['license_type' => 'school']);
        $ebook->forceFill(['is_downloadable' => true])->saveQuietly(); // even if the switch got on somehow

        $holder = $this->user();
        $this->givePass($holder, now()->subDay(), now()->addMonth());

        foreach ([$holder, $this->user('admin')] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/ebooks/{$ebook->id}")->assertJsonPath('can_download', false);
            $this->postJson("/api/ebooks/{$ebook->id}/download")
                ->assertForbidden()->assertJsonPath('code', 'NOT_DOWNLOADABLE');
        }
    }

    // ---- staff and admin -----------------------------------------------------------------

    public function test_public_domain_and_paid_are_checked_on_the_final_values(): void
    {
        Sanctum::actingAs($this->user('librarian'));

        $publicDomain = $this->ebook(false, ['license_type' => 'public_domain']);
        $this->putJson("/api/ebooks/{$publicDomain->id}", ['is_paid' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('is_paid');

        $paid = $this->ebook(true, ['license_type' => 'licensed']);
        $this->putJson("/api/ebooks/{$paid->id}", ['license_type' => 'public_domain'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_paid');
        $this->assertSame('licensed', $paid->fresh()->license_type);

        // Turning is_paid on also turns downloading off
        $school = $this->ebook(false, ['license_type' => 'school', 'is_downloadable' => true]);
        $this->putJson("/api/ebooks/{$school->id}", ['is_paid' => true])->assertOk();
        $this->assertTrue($school->fresh()->is_paid);
        $this->assertFalse($school->fresh()->is_downloadable);
    }

    public function test_admin_plan_prices_are_whole_riel_and_at_least_100(): void
    {
        Sanctum::actingAs($this->user('librarian'));
        $this->putJson("/api/ebook-plans/{$this->plan->id}", ['price_public_khr' => 9000])->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/ebook-plans/{$this->plan->id}", ['price_public_khr' => 50])->assertUnprocessable();
        $this->putJson("/api/ebook-plans/{$this->plan->id}", ['price_school_khr' => 4000.5])->assertUnprocessable();
        $this->putJson("/api/ebook-plans/{$this->plan->id}", ['price_public_khr' => 9000, 'price_school_khr' => 4500])->assertOk();
        $this->assertSame(9000, $this->plan->fresh()->price_public_khr);

        $this->putJson('/api/ebook-settings', ['ebook_school_free' => false])->assertOk()->assertJsonPath('ebook_school_free', false);
    }

    public function test_list_queries_do_not_grow_with_the_number_of_books(): void
    {
        $user = $this->member($this->user(), 'student', verified: false);
        $this->givePass($user, now()->subDay(), now()->addMonth());
        Sanctum::actingAs($user);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->getJson('/api/ebooks?per_page=50')->assertOk();
            DB::disableQueryLog();
            $this->assertTrue(collect($response->json('data'))->every(fn ($e) => $e['can_read'] === true));

            return count(DB::getQueryLog());
        };

        for ($i = 0; $i < 2; $i++) {
            $this->ebook();
        }
        $count(); // warm-up (the user's role is loaded once)
        $few = $count();

        for ($i = 0; $i < 8; $i++) {
            $this->ebook();
        }
        $many = $count();

        $this->assertSame($few, $many);
    }
}
