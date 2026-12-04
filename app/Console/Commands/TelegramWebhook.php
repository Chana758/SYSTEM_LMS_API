<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Command;

/** Production: tell Telegram to send messages to https://<your-api>/api/telegram/webhook */
class TelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {url? : Public https URL of /api/telegram/webhook} {--delete}';
    protected $description = 'Set (or delete) the Telegram webhook';

    public function handle(TelegramClient $client): int
    {
        if ($this->option('delete')) {
            $this->line(json_encode($client->deleteWebhook()));

            return self::SUCCESS;
        }

        $secret = (string) config('services.telegram.webhook_secret');
        if ($secret === '') {
            $this->error('Set TELEGRAM_WEBHOOK_SECRET in .env first (any long random text).');

            return self::FAILURE;
        }

        $url = $this->argument('url') ?: rtrim((string) config('app.url'), '/') . '/api/telegram/webhook';
        if (! str_starts_with($url, 'https://')) {
            $this->error("Telegram needs a public https URL, got: {$url}. On your Mac use: php artisan telegram:poll");

            return self::FAILURE;
        }

        $this->line(json_encode($client->setWebhook($url, $secret)));

        return self::SUCCESS;
    }
}
