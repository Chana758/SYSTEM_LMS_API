<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use App\Services\Telegram\TelegramClient;

/**
 * Something staff should know about (new reservation, sign-up waiting, money received, review…).
 * - Each active admin/librarian gets it in the bell.
 * - Telegram: posted ONCE to the library staff group (TELEGRAM_STAFF_CHAT_ID) when set;
 *   otherwise to each staff member who linked their own Telegram.
 * Members never have to connect anything.
 */
class StaffAlert
{
    public const MARK = 'staff_alert';

    public static function send(string $title, string $message, ?string $link = null, string $type = 'staff', ?int $exceptUserId = null, array $roles = ['admin', 'librarian']): int
    {
        $ids = User::whereHas('role', fn ($q) => $q->whereIn('name', $roles))
            ->where('status', 'active')
            ->when($exceptUserId, fn ($q) => $q->where('id', '!=', $exceptUserId))
            ->pluck('id');

        // An alert must never break what the member was doing (sign-up, payment, review…)
        foreach ($ids as $id) {
            try {
                Notification::create([
                    'user_id' => $id,
                    'title'   => $title,
                    'message' => $message,
                    'type'    => $type,
                    'link'    => $link,
                    'is_read' => false,
                    'sent_at' => now(),
                    'notes'   => self::MARK,
                ]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if (self::groupId() !== '') {
            $send = fn () => rescue(fn () => app(TelegramClient::class)->send(
                self::groupId(),
                self::icon($type) . ' <b>' . e($title) . "</b>\n" . e($message),
                $link ? [['text' => 'បើកក្នុងប្រព័ន្ធ', 'url' => NotificationDelivery::appUrl($link)]] : [],
            ), null, true);
            app()->runningInConsole() ? $send() : app()->terminating($send);
        }

        return $ids->count();
    }

    public static function groupId(): string
    {
        return (string) config('services.telegram.staff_chat_id', '');
    }

    private static function icon(string $type): string
    {
        return match ($type) {
            'reservation' => '📗',
            'payment' => '💳',
            'review' => '⭐',
            'staff' => '🆕',
            'overdue' => '',
            default => '🔔',
        };
    }
}
