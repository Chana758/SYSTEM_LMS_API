<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;

/**
 * Something staff should act on (new reservation, new sign-up waiting, money received…).
 * Each admin/librarian gets it in the bell, and on Telegram when they linked it.
 * Uses Notification::create (not insert) so the Telegram/e-mail delivery runs.
 */
class StaffAlert
{
    public static function send(string $title, string $message, ?string $link = null, string $type = 'staff', ?int $exceptUserId = null, array $roles = ['admin', 'librarian']): int
    {
        $ids = User::whereHas('role', fn ($q) => $q->whereIn('name', $roles))
            ->where('status', 'active')
            ->when($exceptUserId, fn ($q) => $q->where('id', '!=', $exceptUserId))
            ->pluck('id');

        foreach ($ids as $id) {
            Notification::create([
                'user_id' => $id,
                'title'   => $title,
                'message' => $message,
                'type'    => $type,
                'link'    => $link,
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        return $ids->count();
    }
}
