<?php

namespace App\Providers;

use App\Models\Notification;
use App\Services\NotificationDelivery;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The Telegram client needs the bot token from config (the container would pass an empty one).
        $this->app->singleton(\App\Services\Telegram\TelegramClient::class, fn () => \App\Services\Telegram\TelegramClient::make());
    }

    public function boot(): void
    {
        // 05/12: one password standard everywhere: 8+ characters with upper and lower case
        // letters, a number and a symbol (sign-up, activation, reset, change, staff accounts)
        \Illuminate\Validation\Rules\Password::defaults(fn () => \Illuminate\Validation\Rules\Password::min(8)
            ->max(64)->letters()->mixedCase()->numbers()->symbols());

        // A member rated a book: tell the staff group
        \App\Models\BookReview::saved(function (\App\Models\BookReview $r) {
            if (! $r->wasRecentlyCreated && ! $r->wasChanged(['rating', 'comment'])) {
                return;
            }
            $r->loadMissing('book:id,title', 'member.user:id,name');
            \App\Services\StaffAlert::send(
                'វាយតម្លៃសៀវភៅ ' . str_repeat('⭐', max(1, min(5, (int) $r->rating))),
                ($r->member?->user?->name ?? '') . ' · «' . ($r->book?->title ?? '') . '»' . ($r->comment ? ': ' . mb_substr($r->comment, 0, 200) : ''),
                '/books/' . $r->book_id,
                'review',
            );
        });

        // Every in-app notification also goes to Telegram / e-mail (after the response, so pages stay fast).
        Notification::created(function (Notification $n) {
            $send = fn () => rescue(fn () => app(NotificationDelivery::class)->deliver($n), null, true);
            app()->runningInConsole() ? $send() : app()->terminating($send);
        });

        // Refuse destructive artisan commands unless the DB name contains "demo" or "test".
        Event::listen(CommandStarting::class, function (CommandStarting $e) {
            $destructive = ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'db:wipe'];
            if (! in_array($e->command, $destructive, true)) {
                return;
            }
            $conn = config('database.default');
            $db = strtolower((string) config("database.connections.{$conn}.database"));
            if (! str_contains($db, 'demo') && ! str_contains($db, 'test')) {
                fwrite(STDERR, "BLOCKED: '{$e->command}' refused on database '{$db}' (name must contain 'demo' or 'test').\n");
                exit(1);
            }
        });
    }
}