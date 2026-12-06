<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

/**
 * 06/12: asks Bakong about every recent KHQR payment that is not settled yet, so a payment
 * is recorded (fine paid, member notified, staff Telegram) even when the payer closed the
 * screen right after paying. The open payment screen still checks every few seconds; this
 * is the safety net. Runs every minute from the scheduler.
 */
class SweepKhqrPayments extends Command
{
    protected $signature = 'payments:sweep-khqr {--hours=24 : how far back to look}';

    protected $description = 'Ask Bakong about recent unsettled KHQR payments and record the paid ones';

    public function handle(PaymentService $payments): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')));

        $list = Payment::query()
            ->where('method', 'khqr')
            ->whereIn('status', [Payment::PENDING, Payment::EXPIRED])
            ->whereNotNull('qr_string')
            ->where('created_at', '>=', $since)
            // fresh QRs every run; older ones every 5 minutes (keeps Bakong calls low)
            ->where(fn ($q) => $q->where('created_at', '>=', now()->subMinutes(15))
                ->orWhereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', now()->subMinutes(5)))
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $paid = 0;
        foreach ($list as $payment) {
            $after = $payments->refresh($payment, force: false, includeExpired: true);
            if ($after->status === Payment::PAID) {
                $paid++;
                $this->line("paid: {$after->tran_id}");
            }
        }

        $this->info("checked {$list->count()}, newly paid {$paid}");

        return self::SUCCESS;
    }
}
