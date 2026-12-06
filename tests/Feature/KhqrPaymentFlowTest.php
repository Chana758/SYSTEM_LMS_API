<?php

namespace Tests\Feature;

use App\Models\Fine;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\KhqrBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 06/12: the whole KHQR fine payment, with Bakong and Telegram faked (no real money).
 *
 * Runs only on a throw-away test database (name ending in "_test"), never on Neon:
 *   DB_DATABASE=lms_test php artisan test --filter=KhqrPaymentFlowTest
 */
class KhqrPaymentFlowTest extends TestCase
{
    use DatabaseTransactions;

    /** Static "My KHQR" of an ACLEDA account (shared ID khqr@aclb + account number). */
    private const TEMPLATE = '00020101021129380009khqr@aclb0111855200385560206ACLEDA391300042CCY010145204599953031165802KH5910SAM CHANNA6010Phnom Penh6214021009731578486304349A';

    private User $memberUser;
    private User $librarian;
    private Fine $fine;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.' . config('database.default') . '.database');
        if (! str_ends_with($db, '_test')) {
            $this->markTestSkipped("Refusing to run on database '{$db}': use a *_test database.");
        }

        config([
            'payment.driver' => 'bakong',
            'payment.bakong.token' => 'test-token',
            'payment.bakong.khqr_template' => self::TEMPLATE,
            'payment.bakong.khqr_template_usd' => '',
            'payment.bakong.base_url' => 'https://bakong.test',
            'services.telegram.token' => 'test-bot',
            'services.telegram.staff_chat_id' => '-100123',
        ]);
        app()->forgetInstance(\App\Services\Telegram\TelegramClient::class);
        app()->forgetInstance(\App\Services\Payments\PaymentService::class);

        $roles = [];
        foreach (['admin', 'librarian', 'member'] as $name) {
            $roles[$name] = DB::table('roles')->where('name', $name)->value('id')
                ?? DB::table('roles')->insertGetId(['name' => $name]);
        }

        $this->librarian = User::forceCreate(['name' => 'Test Librarian', 'email' => 'lib@test.local', 'password' => bcrypt('x'), 'role_id' => $roles['librarian'], 'status' => 'active']);
        $this->memberUser = User::forceCreate(['name' => 'Test Member', 'email' => 'mem@test.local', 'password' => bcrypt('x'), 'role_id' => $roles['member'], 'status' => 'active']);

        $memberId = DB::table('members')->insertGetId(['user_id' => $this->memberUser->id, 'membership_no' => 'T-0001']);
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Test']);
        $bookId = DB::table('books')->insertGetId(['title' => 'Test Book', 'author' => 'Nobody', 'category_id' => $categoryId]);
        $copyId = DB::table('book_copies')->insertGetId(['book_id' => $bookId, 'barcode' => 'TEST-0001']);
        $borrowId = DB::table('borrow_transactions')->insertGetId([
            'book_copy_id' => $copyId, 'member_id' => $memberId,
            'borrow_date' => now()->subDays(20)->toDateString(), 'due_date' => now()->subDays(6)->toDateString(),
        ]);
        $this->fine = Fine::create(['borrow_id' => $borrowId, 'amount' => 1000, 'reason' => 'overdue', 'status' => 'unpaid']);
    }

    /** What the fake Bakong answers: null = not found, else [amount, currency]. */
    private ?array $bank = null;
    private bool $faked = false;

    /** Fake Bakong (paid or not) and Telegram. One fake; later calls only change the answer. */
    private function fakeBank(?float $paidAmount, string $currency = 'KHR'): void
    {
        $this->bank = $paidAmount === null ? null : [$paidAmount, $currency];
        if ($this->faked) {
            return;
        }
        $this->faked = true;

        Http::fake(function (HttpRequest $r) {
            if (str_contains($r->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => []]);
            }
            if (str_ends_with($r->url(), '/v1/check_transaction_by_md5')) {
                return $this->bank === null
                    ? Http::response(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found', 'data' => null])
                    : Http::response(['responseCode' => 0, 'data' => [
                        'hash' => 'abcdef1234567890', 'fromAccountId' => 'friend@abaa',
                        'toAccountId' => 'khqr@aclb', 'currency' => $this->bank[1], 'amount' => $this->bank[0],
                    ]]);
            }

            return Http::response(['responseCode' => 0, 'data' => ['shortLink' => 'https://bakong.test/s/x']]);
        });
    }

    private function telegramMessages(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'api.telegram.org') && str_ends_with($r->url(), '/sendMessage'))
            ->map(fn ($pair) => $pair[0]['text'])->values()->all();
    }

    private function startQr(): Payment
    {
        $res = $this->actingAs($this->memberUser, 'sanctum')->postJson("/api/fines/{$this->fine->id}/khqr", ['currency' => 'KHR']);
        $res->assertCreated();

        return Payment::findOrFail($res->json('id'));
    }

    private function poll(Payment $payment): \Illuminate\Testing\TestResponse
    {
        Payment::whereKey($payment->id)->update(['last_checked_at' => null]); // skip the 5 s wait between checks

        return $this->actingAs($this->memberUser, 'sanctum')->getJson("/api/payments/{$payment->id}/status");
    }

    public function test_qr_is_a_valid_dynamic_khqr_for_our_account(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $qr = $payment->qr_string;

        $this->assertTrue(KhqrBuilder::verifyCrc($qr), 'CRC must be valid');
        $tags = KhqrBuilder::parse(substr($qr, 0, -8));
        $this->assertSame('12', $tags['01'], 'dynamic QR');
        $this->assertSame('khqr@aclb', KhqrBuilder::parse($tags['29'])['00'], 'payee unchanged');
        $this->assertSame('85520038556', KhqrBuilder::parse($tags['29'])['01'], 'account number unchanged');
        $this->assertSame('1000', $tags['54'], 'amount from the database');
        $this->assertSame('116', $tags['53'], 'Riel');
        $this->assertSame($payment->tran_id, KhqrBuilder::parse($tags['62'])['01'], 'bill number = our tran_id');
        $this->assertArrayHasKey('99', $tags, 'dynamic KHQR needs created/expiry timestamps');
        $this->assertSame(md5($qr), $payment->provider_response['md5'], 'md5 we will ask Bakong about');
    }

    public function test_not_paid_yet_stays_pending_and_says_nothing(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();

        $this->poll($payment)->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('unpaid', $this->fine->fresh()->status);
        $this->assertSame([], $this->telegramMessages());
    }

    public function test_paid_from_another_bank_turns_paid_and_alerts_once(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $this->fakeBank(1000);

        $this->poll($payment)->assertOk()->assertJsonPath('status', 'paid');
        $this->poll($payment)->assertOk()->assertJsonPath('status', 'paid');      // polled again
        $this->artisan('payments:sweep-khqr')->assertSuccessful();               // and the sweep

        $this->assertSame('paid', $this->fine->fresh()->status);
        $this->assertSame('khqr', $this->fine->fresh()->payment_method);
        $this->assertSame('abcdef12', $payment->fresh()->apv, 'Bakong hash kept as reference');
        $this->assertSame(1, Notification::where('user_id', $this->memberUser->id)->where('type', 'fine')->count(), 'member told once');

        $tg = $this->telegramMessages();
        $this->assertCount(1, $tg, 'staff group told exactly once');
        $this->assertStringContainsString('1,000៛', $tg[0]);
        $this->assertStringContainsString($payment->tran_id, $tg[0]);
    }

    public function test_payer_closed_the_screen_the_sweep_still_records_it(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $this->fakeBank(1000);

        // nobody polls: only the scheduler runs
        $this->artisan('payments:sweep-khqr')->assertSuccessful();

        $this->assertSame(Payment::PAID, $payment->fresh()->status);
        $this->assertSame('paid', $this->fine->fresh()->status);
        $this->assertCount(1, $this->telegramMessages());
    }

    public function test_paid_in_the_last_seconds_after_we_marked_it_expired(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $payment->update(['status' => Payment::EXPIRED, 'expires_at' => now()->subMinute()]);
        $this->fakeBank(1000);

        $this->artisan('payments:sweep-khqr')->assertSuccessful();

        $this->assertSame(Payment::PAID, $payment->fresh()->status);
        $this->assertSame('paid', $this->fine->fresh()->status);
    }

    public function test_wrong_amount_is_refused(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $this->fakeBank(500);

        $this->poll($payment)->assertOk()->assertJsonPath('status', 'failed');
        $this->assertSame('unpaid', $this->fine->fresh()->status);
        $this->assertSame([], $this->telegramMessages());
    }

    public function test_wrong_currency_is_refused(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $this->fakeBank(1000, 'USD');

        $this->poll($payment)->assertOk()->assertJsonPath('status', 'failed');
        $this->assertSame('unpaid', $this->fine->fresh()->status);
    }

    public function test_same_bank_acleda_payment_is_confirmed_by_staff(): void
    {
        $this->fakeBank(null); // Bakong never sees ACLEDA -> ACLEDA
        $payment = $this->startQr();
        $this->poll($payment)->assertJsonPath('status', 'pending');

        $this->actingAs($this->memberUser, 'sanctum')
            ->postJson("/api/payments/{$payment->id}/confirm-received", ['reference' => 'FT123456'])
            ->assertForbidden(); // a member cannot confirm their own payment

        $this->actingAs($this->librarian, 'sanctum')
            ->postJson("/api/payments/{$payment->id}/confirm-received", ['reference' => 'FT123456'])
            ->assertOk()->assertJsonPath('status', 'paid');

        $this->assertSame('paid', $this->fine->fresh()->status);
        $this->assertStringStartsWith('MANUAL FT123456', $payment->fresh()->apv);
        $this->assertNotEmpty($this->telegramMessages());
    }

    public function test_fine_already_paid_then_old_qr_paid_warns_staff_to_refund(): void
    {
        $this->fakeBank(null);
        $payment = $this->startQr();
        $this->fine->update(['status' => 'paid', 'paid_at' => now(), 'payment_method' => 'cash']);
        $payment->update(['status' => Payment::EXPIRED]);
        $this->fakeBank(1000);

        $this->artisan('payments:sweep-khqr')->assertSuccessful();

        $tg = $this->telegramMessages();
        $this->assertCount(1, $tg);
        $this->assertStringContainsString('សងវិញ', $tg[0]);
        $this->assertSame('cash', $this->fine->fresh()->payment_method, 'fine record unchanged');
    }
}
