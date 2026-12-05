<?php

namespace App\Services\Payments;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Bakong KHQR (National Bank of Cambodia).
 * - QR is built on our server (KhqrBuilder) and paid into the school's Bakong account.
 * - Status: POST /v1/check_transaction_by_md5 with the Bakong developer token.
 *   responseCode 0 = paid (data has amount/currency/toAccountId), otherwise not paid yet.
 * Token comes from api-bakong.nbc.gov.kh and must be renewed (about every 90 days).
 */
class BakongGateway implements PaymentGateway
{
    public function __construct(
        private string $baseUrl,
        private string $token,
        private string $accountId,
        private string $merchantName,
        private string $merchantCity,
        private int $timeout = 15,
        private string $template = '',
        private string $templateUsd = '',
    ) {
        // With the bank's static KHQR as template, the account comes from it.
        if ($this->accountId === '' && $this->template !== '') {
            $this->accountId = (string) KhqrBuilder::accountIdOf($this->template);
        }
        if ($this->accountId === '') {
            throw new RuntimeException('Set BAKONG_KHQR_TEMPLATE (text of your bank KHQR) or BAKONG_ACCOUNT_ID (e.g. library@aclb) in .env');
        }
    }

    public function name(): string
    {
        return 'bakong';
    }

    /**
     * Currencies a QR can be made in. A bank "My KHQR" belongs to ONE account in ONE currency,
     * so with templates only their currencies are possible. Built from an account ID: both.
     */
    public function currencies(): array
    {
        if ($this->template === '' && $this->templateUsd === '') {
            return ['KHR', 'USD'];
        }

        return array_keys(array_filter($this->templatesByCurrency()));
    }

    /** @return array{KHR?: string, USD?: string} */
    private function templatesByCurrency(): array
    {
        $out = [];
        foreach ([$this->template, $this->templateUsd] as $tpl) {
            if (trim($tpl) === '') {
                continue;
            }
            $code = KhqrBuilder::currencyOf($tpl);
            $out[$code] ??= $tpl;
        }

        return $out;
    }

    public function createQr(Payment $payment, array $customer = []): array
    {
        $templates = $this->templatesByCurrency();
        if ($templates && ! isset($templates[$payment->currency])) {
            throw new RuntimeException("No KHQR template for {$payment->currency}: set BAKONG_KHQR_TEMPLATE_USD, or pay in " . implode('/', array_keys($templates)));
        }

        $qr = $templates
            ? KhqrBuilder::fromTemplate(
                template: $templates[$payment->currency],
                amount: (float) $payment->amount,
                billNumber: $payment->tran_id,
                storeLabel: 'Library',
                terminalLabel: $payment->getAttribute('qr_label') ?: ucfirst(str_replace('_', ' ', $payment->purpose)),
                expiresInMinutes: max(1, (int) config('payment.qr_lifetime_minutes', 10)),
            )
            : KhqrBuilder::individual(
            bakongAccountId: $this->accountId,
            merchantName: $this->merchantName,
            merchantCity: $this->merchantCity,
            amount: (float) $payment->amount,
            currency: $payment->currency,
            billNumber: $payment->tran_id,
            storeLabel: 'Library',
            terminalLabel: $payment->getAttribute('qr_label') ?: ucfirst(str_replace('_', ' ', $payment->purpose)),
            expiresInMinutes: max(1, (int) config('payment.qr_lifetime_minutes', 10)),
        );

        return [
            'qr_string' => $qr,
            'qr_image'  => null, // the frontend draws the QR from qr_string
            'deeplink'  => $this->deeplink($qr),
            'raw'       => ['md5' => KhqrBuilder::md5($qr)],
        ];
    }

    public function checkStatus(Payment $payment): array
    {
        if ($this->token === '') {
            throw new RuntimeException('BAKONG_TOKEN is not set');
        }

        $md5 = KhqrBuilder::md5((string) $payment->qr_string);

        $response = Http::timeout($this->timeout)
            ->withToken($this->token)
            ->acceptJson()
            ->post($this->baseUrl . '/v1/check_transaction_by_md5', ['md5' => $md5]);

        if ($response->status() === 401) {
            throw new RuntimeException('Bakong token is invalid or expired - renew it at api-bakong.nbc.gov.kh');
        }

        $body = $response->json() ?? [];
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        if ((int) ($body['responseCode'] ?? 1) !== 0 || $data === []) {
            return ['status' => 'pending', 'amount' => null, 'currency' => null, 'apv' => null, 'raw' => ['md5' => $md5, 'response' => $body]];
        }

        // The MD5 is of the exact QR we made (our payee inside), so a hit is our payment.
        // Banks that use a shared ID (e.g. khqr@aclb + account number) may report another
        // toAccountId: only refuse when it is clearly someone else's personal ID.
        if (isset($data['toAccountId']) && strcasecmp((string) $data['toAccountId'], $this->accountId) !== 0) {
            Log::warning('Bakong toAccountId differs from ours', ['tran_id' => $payment->tran_id, 'to' => $data['toAccountId'], 'ours' => $this->accountId]);

            if ($this->template === '') {
                return ['status' => 'failed', 'amount' => null, 'currency' => null, 'apv' => null, 'raw' => ['md5' => $md5, 'data' => $data]];
            }
        }

        // The amount must be the one we asked for (no partial payments)
        if (isset($data['amount']) && (float) $data['amount'] + 0.001 < (float) $payment->amount) {
            Log::error('Bakong amount lower than expected', ['tran_id' => $payment->tran_id, 'got' => $data['amount'], 'want' => $payment->amount]);

            return ['status' => 'failed', 'amount' => (float) $data['amount'], 'currency' => $data['currency'] ?? null, 'apv' => null, 'raw' => ['md5' => $md5, 'data' => $data]];
        }

        return [
            'status'   => 'paid',
            'amount'   => isset($data['amount']) ? (float) $data['amount'] : null,
            'currency' => $data['currency'] ?? null,
            'apv'      => isset($data['hash']) ? substr((string) $data['hash'], 0, 8) : null, // short Bakong hash as the reference
            'raw'      => ['md5' => $md5, 'data' => $data],
        ];
    }

    /** Bakong short link that opens a bank app on phones. Optional: null if it fails. */
    private function deeplink(string $qr): ?string
    {
        if ($this->token === '') {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout)
                ->withToken($this->token)
                ->acceptJson()
                ->post($this->baseUrl . '/v1/generate_deeplink_by_qr', [
                    'qr' => $qr,
                    'sourceInfo' => [
                        'appIconUrl'          => 'https://bakong.nbc.gov.kh/images/logo.svg',
                        'appName'             => mb_substr($this->merchantName, 0, 25),
                        'appDeepLinkCallback' => rtrim((string) config('app.frontend_url', config('app.url')), '/') . '/my-fines',
                    ],
                ]);

            return $response->json('data.shortLink');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Days until the JWT token expires, or null if it can't be read. */
    public static function tokenDaysLeft(string $token): ?int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (! isset($payload['exp'])) {
            return null;
        }

        return (int) floor(((int) $payload['exp'] - time()) / 86400);
    }
}
