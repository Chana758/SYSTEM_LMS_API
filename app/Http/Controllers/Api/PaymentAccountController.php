<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\LoginLogger;
use App\Services\Payments\BakongGateway;
use App\Services\Payments\KhqrBuilder;
use App\Services\Payments\PaymentService;
use App\Services\StaffAlert;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 05/12: admin changes the bank accounts that receive KHQR money (៛ and $) from Settings,
 * by pasting or scanning the bank app's "My KHQR". No server restart, no .env edit.
 * A value saved here wins over .env; removing it goes back to .env.
 * The Bakong token stays in .env (it is a secret).
 */
class PaymentAccountController extends Controller
{
    public const KEYS = ['KHR' => 'khqr_template_khr', 'USD' => 'khqr_template_usd'];

    /** The template in use for a currency: Settings first, then .env. */
    public static function template(string $currency): string
    {
        $currency = strtoupper($currency) === 'USD' ? 'USD' : 'KHR';
        $saved = trim((string) Setting::get(self::KEYS[$currency], ''));
        if ($saved !== '') {
            return $saved;
        }

        return trim((string) config($currency === 'USD' ? 'payment.bakong.khqr_template_usd' : 'payment.bakong.khqr_template', ''));
    }

    /** GET /payment-accounts */
    public function index()
    {
        $out = [];
        foreach (self::KEYS as $cur => $key) {
            $tpl = self::template($cur);
            $out[strtolower($cur)] = $tpl === '' ? ['set' => false] : self::describe($tpl) + [
                'set'    => true,
                'source' => trim((string) Setting::get($key, '')) !== '' ? 'settings' : 'env',
            ];
        }

        $days = BakongGateway::tokenDaysLeft((string) config('payment.bakong.token'));

        return response()->json($out + [
            'driver'           => config('payment.driver'),
            'offers'           => PaymentService::khqrCurrencies(),
            'token_days_left'  => $days,
            'waive_limit'      => self::waiveLimit(),
        ]);
    }

    /** PUT /payment-accounts {currency, qr_text} */
    public function update(Request $request)
    {
        $data = $request->validate([
            'currency' => ['required', 'in:KHR,USD'],
            'qr_text'  => ['required', 'string', 'max:512'],
        ]);
        $qr = trim($data['qr_text']);

        if (! KhqrBuilder::verifyCrc($qr) || ! KhqrBuilder::accountIdOf($qr)) {
            throw ValidationException::withMessages(['qr_text' => __('payments.ACCOUNT_QR_INVALID')]);
        }
        if (KhqrBuilder::currencyOf($qr) !== $data['currency']) {
            throw ValidationException::withMessages(['qr_text' => __('payments.ACCOUNT_QR_WRONG_CURRENCY', [
                'want' => $data['currency'], 'got' => KhqrBuilder::currencyOf($qr),
            ])]);
        }
        // A QR with an amount already inside is for one payment, not an account
        $tags = KhqrBuilder::parse(substr($qr, 0, -8));
        if (! empty($tags['54'])) {
            throw ValidationException::withMessages(['qr_text' => __('payments.ACCOUNT_QR_HAS_AMOUNT')]);
        }

        Setting::set(self::KEYS[$data['currency']], $qr, 'string', 'payment_accounts');
        $info = self::describe($qr);
        $this->audit($request, $data['currency'], $info['name'] . ' · ' . $info['account']);

        return response()->json(['message' => __('payments.ACCOUNT_SAVED')] + $this->index()->getData(true));
    }

    /** DELETE /payment-accounts/{currency}: forget the Settings value (back to .env, or off). */
    public function destroy(Request $request, string $currency)
    {
        $currency = strtoupper($currency);
        abort_unless(isset(self::KEYS[$currency]), 404);
        Setting::where('key', self::KEYS[$currency])->delete();
        $this->audit($request, $currency, 'removed');

        return response()->json(['message' => __('payments.ACCOUNT_REMOVED')] + $this->index()->getData(true));
    }

    /** PUT /payment-accounts/waive-limit {amount}: most a librarian may waive alone (Riel). */
    public function waive(Request $request)
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:0', 'max:1000000']]);
        Setting::set('librarian_waive_limit', (string) $data['amount'], 'number', 'payment_settings');

        return response()->json(['message' => __('payments.ACCOUNT_SAVED'), 'waive_limit' => self::waiveLimit()]);
    }

    public static function waiveLimit(): int
    {
        return (int) Setting::get('librarian_waive_limit', 5000);
    }

    /** Name, bank and account number shown to the admin (nothing secret in a KHQR). */
    public static function describe(string $qr): array
    {
        $tags = KhqrBuilder::parse(substr(trim($qr), 0, -8));
        $acc = KhqrBuilder::parse($tags['29'] ?? $tags['30'] ?? '');

        return [
            'currency' => KhqrBuilder::currencyOf($qr),
            'name'     => $tags['59'] ?? '',
            'city'     => $tags['60'] ?? '',
            'bakong'   => $acc['00'] ?? '',
            'account'  => $acc['01'] ?? ($acc['00'] ?? ''),
            'bank'     => $acc['02'] ?? '',
            'mobile'   => KhqrBuilder::parse($tags['62'] ?? '')['02'] ?? '',
        ];
    }

    /** Changing where money goes is sensitive: log it and tell every admin. */
    private function audit(Request $request, string $currency, string $what): void
    {
        LoginLogger::record('payment_account_changed', $request->user(), true, $currency, $what);
        StaffAlert::send(
            __('payments.ACCOUNT_CHANGED_TITLE', ['cur' => $currency]),
            __('payments.ACCOUNT_CHANGED_BODY', ['who' => $request->user()->name, 'what' => $what]),
            '/settings/system',
            'payment',
            null,
            ['admin'],
        );
    }
}
