<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Fine;
use App\Models\Payment;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\PaymentService;
use App\Support\Money;
use Illuminate\Http\Request;

/** B5.1-B5.4: KHQR payments, bank callback and payment history. */
class PaymentController extends Controller
{
    public function __construct(private PaymentService $payments)
    {
    }

    /** POST /fines/{fine}/khqr - the member who owns the fine, or staff at the desk. */
    public function payFine(Request $request, Fine $fine)
    {
        $user = $request->user();
        $isStaff = $this->isStaff($request);

        if (! $isStaff && $fine->borrow?->member?->user_id !== $user->id) {
            return response()->json(['message' => __('payments.NOT_YOUR_FINE')], 403);
        }

        $currency = $this->currency($request);
        $result = $this->payments->startForFine($fine->load('borrow.member.user'), $user, $isStaff ? $user : null, $currency);

        return response()->json($this->present($result['payment'], $result['qr_image'], $result['deeplink']), 201);
    }

    /**
     * POST /payments/counter {amount_khr, currency, note?} - 05/12 "cashier" (like a café till):
     * staff types any amount and shows a KHQR. Also the cheap way to test real payments (100៛).
     * The payment belongs to the staff member who made it; nothing else changes when it is paid.
     */
    public function counter(Request $request)
    {
        $data = $request->validate([
            'amount_khr' => ['required', 'numeric', 'min:100', 'max:10000000'],
            'note'       => ['nullable', 'string', 'max:25'],
        ]);
        $staff = $request->user();

        $result = $this->payments->start(
            $staff, $staff, 'counter', round((float) $data['amount_khr']), $staff, $this->currency($request),
            $data['note'] ?? null,
        );

        return response()->json($this->present($result['payment'], $result['qr_image'], $result['deeplink']), 201);
    }

    /**
     * POST /payments/counter-cash {amount_khr, received_khr, received_usd, change_in, note?}
     * 05/12: the cashier pop-up, paid in cash: counted in the staff member's drawer (daily close).
     */
    public function counterCash(Request $request)
    {
        $data = $request->validate([
            'amount_khr'   => ['required', 'numeric', 'min:100', 'max:10000000'],
            'received_khr' => ['nullable', 'numeric', 'min:0'],
            'received_usd' => ['nullable', 'numeric', 'min:0'],
            'change_in'    => ['nullable', 'in:KHR,USD'],
        ]);
        $staff = $request->user();

        $payment = $this->payments->cash(
            $staff, $staff->id, 'counter', round((float) $data['amount_khr']), $staff,
            (float) ($data['received_khr'] ?? 0), (float) ($data['received_usd'] ?? 0), $data['change_in'] ?? 'KHR'
        );

        return response()->json([
            'message'    => __('payments.CASH_RECORDED'),
            'payment_id' => $payment->id,
            'change_khr' => (float) $payment->change_khr,
            'change_usd' => (float) $payment->change_usd,
        ], 201);
    }

    /** GET /payments/{payment}/status - polled by the QR screen every few seconds. */
    public function status(Request $request, Payment $payment)
    {
        $this->authorizeView($request, $payment);

        return response()->json($this->present($this->payments->refresh($payment)));
    }

    /**
     * POST /payments/payway/callback (public). PayWay calls this after a payment.
     * The body is NOT trusted: we only use tran_id to find the payment, then ask the bank.
     */
    public function paywayCallback(Request $request)
    {
        $tranId = (string) $request->input('tran_id', '');
        $payment = $tranId !== '' ? Payment::where('tran_id', $tranId)->first() : null;

        if ($payment) {
            $this->payments->refresh($payment, force: true);
        }

        return response()->json(['ok' => true]);
    }

    /** GET /payments - staff history of every payment, KHQR and cash (B5.4). */
    public function index(Request $request)
    {
        $query = Payment::with(['user:id,name,email', 'createdBy:id,name'])->latest();

        foreach (['status', 'method', 'purpose'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->input($field));
            }
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->input('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->input('to'));
        }
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('tran_id', 'ilike', "%{$search}%")
                  ->orWhereHas('user', fn ($u) => $u->where('name', 'ilike', "%{$search}%"));
            });
        }

        $summary = [
            // Totals in Riel (amount_khr), whatever currency each payment used
            'refunded_total' => (float) (clone $query)->reorder()->where('status', 'refunded')->sum('amount_khr'),
            'paid_total' => (float) (clone $query)->reorder()->where('status', Payment::PAID)->sum('amount_khr'),
            'paid_count' => (clone $query)->reorder()->where('status', Payment::PAID)->count(),
            'khqr_total' => (float) (clone $query)->reorder()->where('status', Payment::PAID)->where('method', 'khqr')->sum('amount_khr'),
            'cash_total' => (float) (clone $query)->reorder()->where('status', Payment::PAID)->where('method', 'cash')->sum('amount_khr'),
        ];

        return response()->json(
            $query->paginate(min((int) $request->input('per_page', 20), 100))->toArray() + ['summary' => $summary]
        );
    }

    /** GET /payments/{payment}/receipt - printable receipt (owner or staff). */
    public function receipt(Request $request, Payment $payment)
    {
        $this->authorizeView($request, $payment);

        $payment->load(['user:id,name,email,phone', 'createdBy:id,name', 'payable']);
        $payable = $payment->payable;

        $description = match ($payment->purpose) {
            'fine'           => trim(($payable?->title ?: __('payments.REASON_' . strtoupper($payable?->reason ?? 'OTHER'))) . ' - ' . ($payable?->borrow?->bookCopy?->book?->title ?? '')),
            'deposit'        => __('payments.RECEIPT_DEPOSIT'),
            'deposit_refund' => __('payments.RECEIPT_DEPOSIT_REFUND'),
            'ebook_pass'     => __('payments.RECEIPT_EBOOK_PASS', ['months' => $payable?->months]),
            'counter'        => 'Library counter',
            default          => $payment->purpose,
        };

        return response()->json($this->present($payment) + [
            'description'       => $description,
            'member'            => $payment->user?->only('name', 'email', 'phone'),
            'staff'             => $payment->createdBy?->name,
            'cash_received_khr' => (float) $payment->cash_received_khr,
            'cash_received_usd' => (float) $payment->cash_received_usd,
            'change_khr'        => (float) $payment->change_khr,
            'change_usd'        => (float) $payment->change_usd,
            'created_at'        => $payment->created_at,
        ]);
    }

    /** GET /my-payments - a member's own receipts. */
    public function mine(Request $request)
    {
        return response()->json(
            Payment::where('user_id', $request->user()->id)
                ->latest()
                ->paginate(min((int) $request->input('per_page', 15), 50))
        );
    }

    /** POST /payments/{payment}/simulate-paid - staff demo button, fake driver only. */
    public function simulatePaid(Request $request, Payment $payment)
    {
        if ($this->payments->driver() !== 'fake' || app()->environment('production')) {
            return response()->json(['message' => __('payments.SIMULATE_ONLY_TEST')], 403);
        }

        FakeGateway::markPaid($payment);

        return response()->json($this->present($this->payments->refresh($payment, force: true)));
    }

    /**
     * POST /payments/{payment}/confirm-received (admin, librarian). A KHQR payment that the
     * bank shows as received but Bakong cannot find (same-bank transfer). Needs the bank's
     * transaction reference; logged in login history and every admin is alerted.
     */
    public function confirmReceived(Request $request, Payment $payment)
    {
        $data = $request->validate(['reference' => ['required', 'string', 'min:4', 'max:40']]);

        abort_unless($payment->method === 'khqr', 422, __('payments.CONFIRM_ONLY_KHQR'));
        abort_unless(in_array($payment->status, [Payment::PENDING, Payment::EXPIRED], true), 422, __('payments.CONFIRM_NOT_OPEN'));
        abort_if($payment->created_at && $payment->created_at->lt(now()->subDay()), 422, __('payments.CONFIRM_TOO_OLD'));

        $staff = $request->user();
        $payment = $this->payments->confirmManually($payment, $staff, trim($data['reference']));

        \App\Services\LoginLogger::record('khqr_manual_confirm', $staff, true, $payment->tran_id, trim($data['reference']));
        \App\Services\StaffAlert::send(
            __('payments.CONFIRM_ALERT_TITLE'),
            __('payments.CONFIRM_ALERT_BODY', [
                'staff'  => $staff->name,
                'amount' => number_format((float) $payment->amount, $payment->currency === 'USD' ? 2 : 0) . ($payment->currency === 'USD' ? ' $' : '៛'),
                'tran'   => $payment->tran_id,
                'ref'    => trim($data['reference']),
            ]),
            '/fines/payments',
            'payment',
            $staff->id,
            ['admin'],
        );

        return response()->json($this->present($payment));
    }

    /** GET /payment-config: exchange rate + default currency for the ៛/$ switch. */
    public function config()
    {
        return response()->json(Money::publicConfig() + [
            'khqr_currencies' => \App\Services\Payments\PaymentService::khqrCurrencies(),
        ]);
    }

    /** "currency" from the request: KHR (default) or USD. */
    public function currency(Request $request): string
    {
        $request->validate(['currency' => ['nullable', 'in:KHR,USD,khr,usd']]);

        return strtoupper((string) $request->input('currency', 'KHR')) === 'USD' ? 'USD' : 'KHR';
    }

    /** Shared with DepositController so both screens get the same shape. */
    public function presentPayment(Payment $payment, ?string $qrImage = null, ?string $deeplink = null): array
    {
        return $this->present($payment, $qrImage, $deeplink);
    }

    private function present(Payment $payment, ?string $qrImage = null, ?string $deeplink = null): array
    {
        return [
            'id'         => $payment->id,
            'tran_id'    => $payment->tran_id,
            'purpose'    => $payment->purpose,
            'amount'     => (float) $payment->amount,
            'currency'   => $payment->currency,
            'amount_khr' => (float) $payment->amount_khr,
            'exchange_rate' => $payment->exchange_rate ? (float) $payment->exchange_rate : null,
            'method'     => $payment->method,
            'provider'   => $payment->provider,
            'status'     => $payment->status,
            'qr_string'  => $payment->isPending() ? $payment->qr_string : null,
            'qr_image'   => $qrImage,
            'deeplink'   => $deeplink,
            'expires_at' => $payment->expires_at,
            'paid_at'    => $payment->paid_at,
            'apv'        => $payment->apv,
            'test_mode'  => $payment->provider === 'fake',
        ];
    }

    private function authorizeView(Request $request, Payment $payment): void
    {
        abort_unless($this->isStaff($request) || $payment->user_id === $request->user()->id, 403);
    }

    private function isStaff(Request $request): bool
    {
        return in_array($request->user()->role?->name, ['admin', 'librarian'], true);
    }
}
