<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Local development: read the bot's messages by long polling (no public URL needed). */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll {--once : Read one batch and stop}';
    protected $description = 'Run the Telegram bot by long polling (use telegram:webhook on a server instead)';

    public function handle(TelegramClient $client, TelegramBot $bot): int
    {
        if (! $client->enabled()) {
            $this->error('TELEGRAM_BOT_TOKEN is not set in .env');

            return self::FAILURE;
        }

        $me = $client->me();
        if (! ($me['ok'] ?? false)) {
            $this->error('Token refused by Telegram: ' . ($me['description'] ?? 'unknown error'));

            return self::FAILURE;
        }

        $client->deleteWebhook(); // polling and a webhook cannot be used together
        $this->info('Bot @' . ($me['result']['username'] ?? '?') . ' is listening… (Ctrl+C to stop)');

        $offset = (int) Cache::get('telegram:offset', 0);
        $backoff = 0;
        do {
            $started = microtime(true);
            $updates = $client->updates($offset, $this->option('once') ? 1 : 25);

            // A long poll waits ~25 s when idle. Coming back empty at once = no internet / DNS
            // or Telegram error: wait 5 → 10 → … 60 s instead of hammering the log every millisecond.
            if (! $updates && ! $this->option('once') && microtime(true) - $started < 2) {
                $backoff = min(60, max(5, $backoff * 2));
                $this->warn(now()->format('H:i:s') . "  Telegram not reachable, retrying in {$backoff}s…");
                sleep($backoff);
                continue;
            }
            $backoff = 0;

            foreach ($updates as $update) {
                $offset = (int) $update['update_id'] + 1;
                Cache::forever('telegram:offset', $offset);
                $text = $update['message']['text'] ?? '';
                $this->line(now()->format('H:i:s') . '  ' . ($update['message']['from']['first_name'] ?? '?') . ': ' . mb_substr(preg_replace('/^\/start\s+\S+/', '/start ••••', $text), 0, 60));
                try {
                    $bot->handle($update);
                } catch (\Throwable $e) {
                    report($e);
                    $this->error($e->getMessage());
                }
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
