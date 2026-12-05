<?php

namespace App\Console\Commands;

use App\Services\Payments\KhqrBuilder;
use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

/**
 * 05/12: check the bank "My KHQR" texts in .env before taking real money:
 * which account and currency each one is, whether it is copied correctly (CRC),
 * and which ៛ / $ choices the pay screen will show. Prints no secrets.
 */
class KhqrCheck extends Command
{
    protected $signature = 'payments:khqr-check';

    protected $description = 'Check BAKONG_KHQR_TEMPLATE (៛) and BAKONG_KHQR_TEMPLATE_USD ($) and show what the pay screen offers';

    public function handle(): int
    {
        $rows = [];
        $ok = true;
        foreach ([
            'KHR account (Settings or BAKONG_KHQR_TEMPLATE)'     => \App\Http\Controllers\Api\PaymentAccountController::template('KHR'),
            'USD account (Settings or BAKONG_KHQR_TEMPLATE_USD)' => \App\Http\Controllers\Api\PaymentAccountController::template('USD'),
        ] as $name => $tpl) {
            if (trim($tpl) === '') {
                $rows[] = [$name, '—', '—', 'not set', ''];
                continue;
            }
            if (! KhqrBuilder::verifyCrc(trim($tpl))) {
                $rows[] = [$name, '?', '?', 'BAD (copy the QR text again)', ''];
                $ok = false;
                continue;
            }
            $cur = KhqrBuilder::currencyOf($tpl);
            try {
                $sample = KhqrBuilder::fromTemplate($tpl, $cur === 'USD' ? 0.10 : 100, 'TEST', 'Library', 'Check');
                $test = KhqrBuilder::verifyCrc($sample) ? 'sample QR OK' : 'sample QR BAD';
            } catch (\Throwable $e) {
                $test = $e->getMessage();
                $ok = false;
            }
            // Shared bank IDs (ACLEDA "khqr@aclb") carry the real account number in sub-tag 01
            $acc = KhqrBuilder::parse(KhqrBuilder::parse(substr(trim($tpl), 0, -8))['29'] ?? '');
            $rows[] = [$name, $cur, trim(($acc['00'] ?? '') . ' · ' . ($acc['01'] ?? ''), ' ·'), 'OK', $test];
            if (str_starts_with($name, 'USD') && $cur !== 'USD') {
                $this->warn('BAKONG_KHQR_TEMPLATE_USD is a ' . $cur . ' account: copy the QR of the DOLLAR account.');
                $ok = false;
            }
        }

        $this->table(['.env key', 'Currency', 'Bakong account', 'Text', 'Test'], $rows);
        $this->info('Pay screen offers: ' . implode(' and ', PaymentService::khqrCurrencies()));
        $this->line('Driver: ' . config('payment.driver') . ' (fake = no real money)');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
