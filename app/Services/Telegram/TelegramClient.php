<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Thin wrapper around the Telegram Bot API (https://core.telegram.org/bots/api). */
class TelegramClient
{
    public function __construct(private string $token = '') {}

    public static function make(): self
    {
        return new self((string) config('services.telegram.token'));
    }

    public function enabled(): bool
    {
        return $this->token !== '';
    }

    /** Send an HTML message. $buttons = [['text' => 'Open', 'url' => 'https://…'], …] (one row). */
    public function send(string $chatId, string $html, array $buttons = []): bool
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => mb_substr($html, 0, 4000),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        // Telegram refuses buttons that point to localhost / private IPs, so only add public https links.
        $buttons = array_values(array_filter($buttons, fn ($b) => self::publicUrl($b['url'] ?? '')));
        if ($buttons) {
            $payload['reply_markup'] = ['inline_keyboard' => [$buttons]];
        }

        $res = $this->call('sendMessage', $payload, 8);

        return (bool) ($res['ok'] ?? false);
    }

    /** Long polling (local development, no public URL needed). */
    public function updates(int $offset, int $timeout = 25): array
    {
        $res = $this->call('getUpdates', ['offset' => $offset, 'timeout' => $timeout, 'allowed_updates' => ['message']], $timeout + 10);

        return ($res['ok'] ?? false) ? ($res['result'] ?? []) : [];
    }

    public function setWebhook(string $url, string $secret): array
    {
        return $this->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message'], 'drop_pending_updates' => true], 15);
    }

    public function deleteWebhook(): array
    {
        return $this->call('deleteWebhook', ['drop_pending_updates' => false], 15);
    }

    public function me(): array
    {
        return $this->call('getMe', [], 10);
    }

    private function call(string $method, array $payload, int $timeout): array
    {
        if (! $this->enabled()) {
            return ['ok' => false, 'description' => 'TELEGRAM_BOT_TOKEN is not set'];
        }

        try {
            $res = Http::timeout($timeout)->acceptJson()
                ->post("https://api.telegram.org/bot{$this->token}/{$method}", $payload);

            $json = $res->json() ?? [];
            if (! ($json['ok'] ?? false)) {
                Log::warning("Telegram {$method} failed", ['status' => $res->status(), 'description' => $json['description'] ?? null]);
            }

            return $json;
        } catch (\Throwable $e) {
            // The bot token is part of the URL: never write it to the log
            $error = str_replace($this->token, '***', $e->getMessage());
            Log::warning("Telegram {$method} error: " . $error);

            return ['ok' => false, 'description' => $error];
        }
    }

    private static function publicUrl(string $url): bool
    {
        if (! str_starts_with($url, 'https://')) {
            return false;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);

        return $host !== '' && $host !== 'localhost' && ! filter_var($host, FILTER_VALIDATE_IP);
    }
}
