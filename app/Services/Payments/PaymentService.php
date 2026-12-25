<?php

namespace App\Services\Payments;

use App\Models\EbookPass;
use App\Models\EbookPlan;
use App\Models\Fine;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * B5.1-B5.3: the one place money is handled.
 *
 * Rules:
 * - The amount always comes from the database (the fine), never from the request.
 * - A payment becomes "paid" only after the bank's check-transaction says so,
 *   and only if the bank's amount matches ours.
 * - Marking paid is idempotent: a second callback or poll changes nothing.
 *
 * Other modules (deposit B6.2, e-book rental B8.3) add a purpose here and call create().
 */
class PaymentService
{
    private ?PaymentGateway $gateway;

    public function __construct(?PaymentGateway $gateway = null)
    {
        $this->gateway = $gateway; // made on first KHQR use, so cash works without bank keys
    }

    private function gateway(): PaymentGateway
    {
        return $this->gateway ??= GatewayFactory::make();
    }

    public function driver(): string
    {
        return $this->gateway()->name();
    }

    /** Start (or reuse) a KHQR payment for a member's deposit (B6.2). */
    public function startForDeposit(\App\Models\Member $member, User $payer, ?User $staff = null, string $currency = 'KHR'): array
    {
        app(\App\Services\DepositService::class)->assertUnpaid($member);

        return $this->start($member, $member->user, 'deposit', (float) $member->deposit_amount, $staff, $currency);
    }

    /** Start (or reuse) a KHQR payment for one unpaid fine. */
    public function startForFine(Fine $fine, User $payer, ?User $staff = null, string $currency = 'KHR'): array
    {
        if ($fine->status !== 'unpaid') {
            throw ValidationException::withMessages(['fine' => __('payments.FINE_NOT_UNPAID')]);
        }

        $owner = $fine->borrow?->member?->user;
        if (! $owner) {
            throw ValidationException::withMessages(['fine' => __('payments.FINE_HAS_NO_MEMBER')]);
        }

        return $this->start($fine, $owner, 'fine', (float) $fine->amount, $staff, $currency);
    }

    /**
     * B8.3: start (or reuse) a KHQR payment for an e-book pass. The price comes from the
     * plan in the database (school or public price), never from the request.
     * A pending pass for the same user, plan and price is reused.
     */
    public function startForEbookPass(User $user, EbookPlan $plan, string $currency = 'KHR'): array
    {
        $access = app(\App\Services\EbookAccess::class);

        if ($user->status !== 'active') {
            throw ValidationException::withMessages(['pass' => __('ebook_pass.ACCOUNT_NOT_ACTIVE')]);
        }
        if (! $plan->is_active) {
            throw ValidationException::withMessages(['plan' => __('ebook_pass.PLAN_INACTIVE')]);
        }
        if ($access->readsPaidFree($user)) {
            throw ValidationException::withMessages(['pass' => __('ebook_pass.ALREADY_FREE')]);
        }

        $amountKhr = $access->priceFor($user, $plan)['amount_khr'];

        $pass = DB::transaction(function () use ($user, $plan, $amountKhr) {
            User::whereKey($user->id)->lockForUpdate()->first(); // a double click makes one pending pass

            return EbookPass::where('user_id', $user->id)
                ->where('plan_id', $plan->id)
                ->where('status', EbookPass::PENDING)
                ->where('months', $plan->months)
                ->where('amount_khr', $amountKhr)
                ->latest('id')
                ->first()
                ?? EbookPass::create([
                    'user_id'    => $user->id,
                    'plan_id'    => $plan->id,
                    'months'     => $plan->months,
                    'amount_khr' => $amountKhr,
                    'status'     => EbookPass::PENDING,
                ]);
        });

        return $this->start($pass, $user, 'ebook_pass', (float) $amountKhr, null, $currency, 'Ebook pass') + ['pass' => $pass];
    }

    /**
     * Generic start: reuse a pending, unexpired QR for the same item and currency,
     * otherwise ask the bank for a new one. $amountKhr is what the library is owed in Riel;
     * $currency (KHR or USD) is what the payer chose to pay in.
     *
     * @return array{payment: Payment, qr_image: ?string, deeplink: ?string}
     */
    /** Currencies the KHQR can be made in (for the ៛/$ switch). */
    public static function khqrCurrencies(): array
    {
        try {
            $gw = app(self::class)->gateway();
            $list = method_exists($gw, 'currencies') ? $gw->currencies() : ['KHR', 'USD'];
        } catch (\Throwable) {
            $list = ['KHR'];
        }

        return $list ?: ['KHR'];
    }

    public function start($payable, User $owner, string $purpose, float $amountKhr, ?User $staff = null, string $currency = 'KHR', ?string $label = null): array
    {
        $currency = strtoupper($currency) === 'USD' ? 'USD' : 'KHR';
        // The bank account may take only one currency: make the QR in one it accepts
        $accepted = self::khqrCurrencies();
        if (! in_array($currency, $accepted, true)) {
            $currency = $accepted[0];
        }

        if ($amountKhr < 100) {
            throw ValidationException::withMessages(['amount' => __('payments.AMOUNT_TOO_SMALL')]);
        }

        $rate = Money::rate();
        $amount = Money::charge($amountKhr, $currency, $rate);

        $existing = Payment::where('payable_type', $payable->getMorphClass())
            ->where('payable_id', $payable->getKey())
            ->where('status', Payment::PENDING)
            ->latest()
            ->first();

        if ($existing && ! $existing->isExpired() && $existing->currency === $currency && (float) $existing->amount === $amount) {
            return ['payment' => $existing, 'qr_image' => null, 'deeplink' => null];
        }

        if ($existing) {
            $existing->update(['status' => Payment::EXPIRED]);
        }

        $payment = Payment::create([
            'tran_id'      => $this->newTranId(),
            'user_id'      => $owner->id,
            'payable_type' => $payable->getMorphClass(),
            'payable_id'   => $payable->getKey(),
            'purpose'      => $purpose,
            'amount'       => $amount,
            'currency'     => $currency,
            'amount_khr'   => $amountKhr,
            'exchange_rate'=> $currency === 'USD' ? $rate : null,
            'method'       => 'khqr',
            'provider'     => $this->gateway()->name(),
            'status'       => Payment::PENDING,
            'expires_at'   => now()->addMinutes((int) config('payment.qr_lifetime_minutes', 10)),
            'created_by'   => $staff?->id,
        ]);

        try {
            // The label shows in the payer's bank app (e.g. "Photocopy"); KHQR text is ASCII only
            $ascii = trim(preg_replace('/[^\x20-\x7E]/', '', (string) $label) ?? '');
            if ($ascii !== '') {
                $payment->setAttribute('qr_label', $ascii);
            }
            $qr = $this->gateway()->createQr($payment, $this->customer($owner));
            unset($payment->qr_label); // not a column
        } catch (\Throwable $e) {
            unset($payment->qr_label);
            $payment->update(['status' => Payment::FAILED, 'provider_response' => ['error' => $e->getMessage()]]);
            Log::warning('KHQR create failed', ['tran_id' => $payment->tran_id, 'error' => $e->getMessage()]);
            throw ValidationException::withMessages(['payment' => __('payments.BANK_ERROR')]);
        }

        $payment->update(['qr_string' => $qr['qr_string'], 'provider_response' => $qr['raw']]);

        return ['payment' => $payment->fresh(), 'qr_image' => $qr['qr_image'], 'deeplink' => $qr['deeplink']];
    }

    /**
     * Ask the bank and update the payment. Safe to call many times (polling + callback).
     * $force skips the small wait between two checks (used by the bank callback).
     */
    public function refresh(Payment $payment, bool $force = false, bool $includeExpired = false): Payment
    {
        // The background sweep also re-checks QRs we marked expired: a payer may have paid
        // in the last seconds, or after the member asked for a new QR (៛/$ switch).
        $checkable = $payment->isPending()
            || ($includeExpired && $payment->status === Payment::EXPIRED && $payment->method === 'khqr' && $payment->qr_string);
        if (! $checkable) {
            return $payment;
        }

        $interval = (int) config('payment.check_interval_seconds', 5);
        if (! $force && $payment->last_checked_at && $payment->last_checked_at->gt(now()->subSeconds($interval))) {
            return $payment;
        }

        $payment->update(['last_checked_at' => now()]);

        try {
            $result = $this->gateway()->checkStatus($payment);
        } catch (\Throwable $e) {
            Log::warning('KHQR check failed', ['tran_id' => $payment->tran_id, 'error' => $e->getMessage()]);
            return $payment;
        }

        if ($result['status'] === 'paid') {
            return $this->markPaid($payment, $result);
        }

        if (in_array($result['status'], ['failed', 'cancelled'], true)) {
            $payment->update(['status' => $result['status'] === 'failed' ? Payment::FAILED : Payment::CANCELLED]);
        } elseif ($payment->isExpired() && $result['status'] !== 'pending') {
            $payment->update(['status' => Payment::EXPIRED]);
        }

        return $payment->fresh();
    }

    /**
     * Cash at the desk for a fine (B5.4). Received in Riel and/or Dollars;
     * nothing entered = the exact amount in Riel.
     */
    public function recordCash(Fine $fine, User $staff, float $receivedKhr = 0, float $receivedUsd = 0, string $changeIn = 'KHR'): Payment
    {
        return DB::transaction(function () use ($fine, $staff, $receivedKhr, $receivedUsd, $changeIn) {
            $fine = Fine::whereKey($fine->id)->lockForUpdate()->firstOrFail();

            if ($fine->status !== 'unpaid') {
                throw ValidationException::withMessages(['fine' => __('payments.FINE_NOT_UNPAID')]);
            }

            $payment = $this->cash(
                $fine, (int) ($fine->borrow?->member?->user_id ?? $staff->id), 'fine',
                (float) $fine->amount, $staff, $receivedKhr, $receivedUsd, $changeIn
            );

            $fine->update(['status' => 'paid', 'paid_at' => now(), 'payment_method' => 'cash']);

            return $payment;
        });
    }

    /**
     * One cash payment row. The amount owed comes from the database; the cash received
     * (៛ and/or $ at today's rate) must cover it. Change: all in Riel (rounded down to 100៛),
     * or $changeIn = 'USD': whole dollars first, the rest in Riel.
     */
    public function cash($payable, int $ownerId, string $purpose, float $amountKhr, User $staff, float $receivedKhr = 0, float $receivedUsd = 0, string $changeIn = 'KHR'): Payment
    {
        $receivedKhr = max(0, round($receivedKhr));
        $receivedUsd = max(0, round($receivedUsd, 2));

        if ($receivedKhr == 0 && $receivedUsd == 0) {
            $receivedKhr = $amountKhr; // exact change in Riel
        }

        if ($receivedKhr > 100000000 || $receivedUsd > 25000) {
            throw ValidationException::withMessages(['received' => __('payments.CASH_TOO_MUCH')]);
        }

        $rate = Money::rate();
        $totalKhr = $receivedKhr + $receivedUsd * $rate;

        if ($totalKhr + 0.5 < $amountKhr) {
            throw ValidationException::withMessages(['received' => __('payments.CASH_NOT_ENOUGH', [
                'short' => number_format($amountKhr - $totalKhr),
            ])]);
        }

        [$changeKhr, $changeUsd] = self::splitChange($totalKhr - $amountKhr, $rate, $changeIn);

        return Payment::create([
            'tran_id'           => $this->newTranId(),
            'user_id'           => $ownerId,
            'payable_type'      => $payable->getMorphClass(),
            'payable_id'        => $payable->getKey(),
            'purpose'           => $purpose,
            'amount'            => $amountKhr,
            'currency'          => 'KHR',
            'amount_khr'        => $amountKhr,
            'exchange_rate'     => $receivedUsd > 0 ? $rate : null,
            'cash_received_khr' => $receivedKhr,
            'cash_received_usd' => $receivedUsd,
            'change_khr'        => $changeKhr,
            'change_usd'        => $changeUsd,
            'method'            => 'cash',
            'provider'          => 'desk',
            'status'            => Payment::PAID,
            'paid_at'           => now(),
            'created_by'        => $staff->id,
        ]);
    }

    /**
     * 06/12: staff saw the money in the library's bank app but Bakong never reported it
     * (same-bank transfer). Marks the KHQR payment paid with the bank's reference.
     */
    public function confirmManually(Payment $payment, User $staff, string $reference): Payment
    {
        return $this->markPaid($payment, [
            'amount'   => (float) $payment->amount,
            'currency' => $payment->currency,
            'apv'      => mb_substr('MANUAL ' . $reference, 0, 50),
            'raw'      => ['manual' => true, 'confirmed_by' => $staff->id, 'reference' => $reference, 'at' => now()->toIso8601String()],
        ]);
    }

    private function markPaid(Payment $payment, array $result): Payment
    {
        return DB::transaction(function () use ($payment, $result) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->first();

            if ($payment->status === Payment::PAID) {
                return $payment; // already handled by another request
            }

            // The bank must have charged exactly what we asked for, in the same currency.
            $wrongCurrency = ! empty($result['currency']) && strtoupper((string) $result['currency']) !== $payment->currency;
            if ($wrongCurrency || ($result['amount'] !== null && abs($result['amount'] - (float) $payment->amount) > 0.009)) {
                $payment->update(['status' => Payment::FAILED, 'provider_response' => ['amount_mismatch' => $result['raw']]]);
                Log::error('KHQR amount mismatch', ['tran_id' => $payment->tran_id, 'bank' => $result['amount'], 'ours' => $payment->amount]);
                return $payment;
            }

            $payment->update([
                'status'            => Payment::PAID,
                'paid_at'           => now(),
                'apv'               => $result['apv'],
                'provider_response' => $result['raw'],
            ]);

            $this->applyToPayable($payment);

            return $payment;
        });
    }

    /** What "paid" means for each purpose. */
    private function applyToPayable(Payment $payment): void
    {
        if ($payment->purpose === 'ebook_pass') {
            $this->activateEbookPass($payment);

            return;
        }

        // Paid twice? (e.g. an old QR paid after the fine was settled another way): staff must refund.
        $alreadyPaid = $payment->purpose === 'fine'
            && Fine::whereKey($payment->payable_id)->where('status', '!=', 'unpaid')->exists();

        \App\Services\StaffAlert::send(
            $alreadyPaid ? '⚠️ ទទួលប្រាក់ KHQR ពីរដង — ត្រូវសងវិញ' : 'បានទទួលប្រាក់តាម KHQR',
            number_format((float) ($payment->amount_khr ?? $payment->amount)) . '៛ · ' . (['deposit' => 'ប្រាក់កក់', 'counter' => 'តុគិតលុយ', 'ebook_pass' => self::EBOOK_PASS_LABEL][$payment->purpose] ?? 'ពិន័យ')
                . ' · ' . ($payment->user?->name ?? '') . ' · ' . $payment->tran_id
                . ($alreadyPaid ? ' · ពិន័យនេះបានបង់រួចហើយ' : ''),
            '/fines/payments',
            'payment',
        );

        if ($payment->purpose === 'fine') {
            $fine = Fine::whereKey($payment->payable_id)->lockForUpdate()->first();

            if ($fine && $fine->status === 'unpaid') {
                $fine->update(['status' => 'paid', 'paid_at' => now(), 'payment_method' => 'khqr']);
            }

            Notification::create([
                'user_id' => $payment->user_id,
                'title'   => __('payments.NOTIFY_PAID_TITLE'),
                'message' => __('payments.NOTIFY_PAID_BODY', ['amount' => number_format((float) $payment->amount_khr)]),
                'type'    => 'fine',
                'link'    => '/my-fines',
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        if ($payment->purpose === 'deposit') {
            $member = \App\Models\Member::whereKey($payment->payable_id)->lockForUpdate()->first();
            if ($member) {
                app(\App\Services\DepositService::class)->markPaid($member);
            }
        }
    }

    /** Staff alerts are in Khmer; the e-book label carries English too. */
    private const EBOOK_PASS_LABEL = 'កាតអានសៀវភៅអេឡិចត្រូនិក (e-book pass)';

    /**
     * B8.3: the bank confirmed an e-book pass payment. Runs inside markPaid's transaction.
     * "Already paid" is decided only after the user row and the pass row are locked, so two
     * payments can never both add months. The staff alert is sent after that decision.
     */
    private function activateEbookPass(Payment $payment): void
    {
        User::whereKey($payment->user_id)->lockForUpdate()->first();
        $pass = EbookPass::whereKey($payment->payable_id)->lockForUpdate()->first();

        $alreadyPaid = ! $pass || $pass->status !== EbookPass::PENDING;

        if (! $alreadyPaid) {
            // Start now, or when the LATEST of the user's paid passes ends (it may start in the future)
            $latestEnd = EbookPass::where('user_id', $pass->user_id)
                ->whereKeyNot($pass->id)
                ->notEnded()
                ->max('ends_at');

            $start = $latestEnd ? \Illuminate\Support\Carbon::parse($latestEnd) : now();
            if ($start->lt(now())) {
                $start = now();
            }

            $pass->update([
                'status'    => EbookPass::ACTIVE,
                'starts_at' => $start,
                'ends_at'   => $start->copy()->addMonthsNoOverflow($pass->months),
            ]);
        }

        \App\Services\StaffAlert::send(
            $alreadyPaid ? '⚠️ ទទួលប្រាក់ KHQR ពីរដង — ត្រូវសងវិញ' : 'បានទទួលប្រាក់តាម KHQR',
            number_format((float) ($payment->amount_khr ?? $payment->amount)) . '៛ · ' . self::EBOOK_PASS_LABEL
                . ' · ' . ($payment->user?->name ?? '') . ' · ' . $payment->tran_id
                . ($alreadyPaid ? ' · កាតនេះបានបង់រួចហើយ (already paid)' : ''),
            '/fines/payments',
            'payment',
        );

        // In the refund case the member is told staff will refund, never that months were added
        Notification::create($alreadyPaid ? [
            'user_id' => $payment->user_id,
            'title'   => __('payments.NOTIFY_PASS_DUPLICATE_TITLE'),
            'message' => __('payments.NOTIFY_PASS_DUPLICATE_BODY', ['amount' => number_format((float) $payment->amount_khr)]),
            'type'    => 'payment',
            'link'    => '/my-fines',
            'is_read' => false,
            'sent_at' => now(),
        ] : [
            'user_id' => $payment->user_id,
            'title'   => __('payments.NOTIFY_PASS_TITLE'),
            'message' => __('payments.NOTIFY_PASS_BODY', [
                'months' => $pass->months,
                'start'  => $pass->starts_at->format('d/m/Y'),
                'end'    => $pass->ends_at->format('d/m/Y'),
            ]),
            'type'    => 'payment',
            'link'    => '/digital-library',
            'is_read' => false,
            'sent_at' => now(),
        ]);
    }

    private function customer(User $user): array
    {
        $parts = preg_split('/\s+/', trim((string) $user->name), 2);

        return [
            'first_name' => $parts[0] ?? '',
            'last_name'  => $parts[1] ?? '',
            'email'      => (string) $user->email,
            'phone'      => (string) $user->phone,
        ];
    }

    /** 20 characters max (PayWay): "LIB" + yymmddHHMMSS + 5 random. */
    /**
     * Change owed (in Riel) -> [riel, dollars].
     * KHR: all Riel, rounded down to 100. USD: whole dollars, then the rest in Riel.
     */
    public static function splitChange(float $changeKhr, float $rate, string $changeIn = 'KHR'): array
    {
        $changeKhr = max(0, $changeKhr);

        if (strtoupper($changeIn) === 'USD' && $rate > 0) {
            $usd = floor(($changeKhr + 0.5) / $rate);
            $rest = floor(($changeKhr - $usd * $rate) / 100) * 100;

            return [max(0, $rest), $usd];
        }

        return [floor($changeKhr / 100) * 100, 0];
    }

    public function newTranId(): string
    {
        do {
            $id = 'LIB' . now()->format('ymdHis') . strtoupper(Str::random(5));
        } while (Payment::where('tran_id', $id)->exists());

        return $id;
    }
}
