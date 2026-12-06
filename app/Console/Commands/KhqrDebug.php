<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Payments\KhqrBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * 06/12: why did a KHQR payment stay "waiting"? Asks Bakong about the latest KHQR
 * payments by MD5 and prints its exact answer (no token, no QR text).
 */
class KhqrDebug extends Command
{
    protected $signature = 'payments:khqr-debug {--hours=6 : look back this many hours} {--limit=5}';

    protected $description = 'Ask Bakong about recent KHQR payments and print its answer';

    public function handle(): int
    {
        $token = (string) config('payment.bakong.token');
        $base = rtrim((string) config('payment.bakong.base_url', 'https://api-bakong.nbc.gov.kh'), '/');
        if ($token === '') {
            $this->error('BAKONG_TOKEN is empty');

            return self::FAILURE;
        }

        $rows = Payment::whereNotNull('qr_string')
            ->where('created_at', '>=', now()->subHours((int) $this->option('hours')))
            ->latest()->limit((int) $this->option('limit'))->get();
        if ($rows->isEmpty()) {
            $this->warn('No KHQR payments in that time.');

            return self::SUCCESS;
        }

        foreach ($rows as $p) {
            $md5 = KhqrBuilder::md5((string) $p->qr_string);
            try {
                $res = Http::timeout(15)->withToken($token)->acceptJson()
                    ->post($base . '/v1/check_transaction_by_md5', ['md5' => $md5]);
                $b = $res->json() ?? [];
                $d = is_array($b['data'] ?? null) ? $b['data'] : [];
                $answer = 'HTTP ' . $res->status() . ' · code ' . ($b['responseCode'] ?? '?') . ' · ' . ($b['responseMessage'] ?? '') . ' · errorCode ' . ($b['errorCode'] ?? '-')
                    . ($d ? ' · FOUND from ' . ($d['fromAccountId'] ?? '?') . ' to ' . ($d['toAccountId'] ?? '?') . ' ' . ($d['amount'] ?? '') . ' ' . ($d['currency'] ?? '') : '');
            } catch (\Throwable $e) {
                $answer = 'ERROR ' . $e->getMessage();
            }
            $this->line(sprintf('%s  %s  %s %s  [%s]  → %s', $p->created_at?->format('H:i'), $p->tran_id, number_format((float) $p->amount, $p->currency === 'USD' ? 2 : 0), $p->currency, $p->status, $answer));
        }
        $this->newLine();
        $this->line('code 1 / "not found" for a payment you saw arrive = Bakong never saw it (e.g. ACLEDA app → ACLEDA account stays inside the bank).');

        return self::SUCCESS;
    }
}
