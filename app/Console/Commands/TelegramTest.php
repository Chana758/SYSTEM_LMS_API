<?php

namespace App\Console\Commands;

use App\Services\StaffAlert;
use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Command;

/** 06/12: send one test message to the staff Telegram group and say what went wrong if it fails. */
class TelegramTest extends Command
{
    protected $signature = 'telegram:test';

    protected $description = 'Send a test message to the staff Telegram group (TELEGRAM_STAFF_CHAT_ID)';

    public function handle(TelegramClient $client): int
    {
        if (! $client->enabled()) {
            $this->error('TELEGRAM_BOT_TOKEN is empty → set it in .env, then php artisan config:clear');

            return self::FAILURE;
        }
        $chat = StaffAlert::groupId();
        if ($chat === '') {
            $this->error('TELEGRAM_STAFF_CHAT_ID is empty → type /chatid in the staff group, put the number in .env, php artisan config:clear');

            return self::FAILURE;
        }
        $ok = $client->send($chat, "✅ <b>Smart Nexus</b>\nតេស្តក្រុមបុគ្គលិក — Telegram ដំណើរការ (" . now()->format('d/m/Y H:i') . ')');
        $ok ? $this->info("Sent to the staff group {$chat}. Check Telegram.")
            : $this->error('Telegram refused or could not be reached: check internet, the bot is still in the group, and the token was not revoked. Details: storage/logs/laravel.log');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
