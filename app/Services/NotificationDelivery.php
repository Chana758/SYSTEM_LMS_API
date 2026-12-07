<?php

namespace App\Services;

use App\Mail\LibraryNotificationMail;
use App\Models\Notification;
use App\Services\Telegram\TelegramClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Every in-app notification is also sent to the person's Telegram (when linked) and
 * e-mail (when the server has a real mailer), each one switchable in their preferences.
 */
class NotificationDelivery
{
    public function __construct(private TelegramClient $telegram) {}

    /** @return array{telegram: bool|null, email: bool|null}  null = not attempted */
    public function deliver(Notification $n): array
    {
        $user = $n->user()->with('preference', 'role')->first();
        $out = ['telegram' => null, 'email' => null];
        if (! $user || in_array($user->role?->name, ['kiosk'], true)) {
            return $out;
        }

        $pref = $user->preference;

        // Staff alerts already went to the staff group in one message
        $inGroup = $n->notes === StaffAlert::MARK && StaffAlert::groupId() !== '';

        if (! $inGroup && $user->telegram_chat_id && \App\Services\Telegram\TelegramBot::allowedFor($user) && $this->telegram->enabled() && ($pref?->telegram_notifications ?? true)) {
            $out['telegram'] = $this->telegram->send(
                (string) $user->telegram_chat_id,
                $this->telegramText($n),
                $n->link ? [['text' => 'បើកក្នុង App', 'url' => self::appUrl($n->link)]] : [],
            );
        }

        if ($n->notes !== StaffAlert::MARK && self::mailWanted($n) && self::mailReady() && $user->email && ! self::isTestAddress($user->email) && ($pref?->email_notifications ?? true)) {
            try {
                Mail::to($user->email, $user->name)->queue(new LibraryNotificationMail($n, $user->name));
                $out['email'] = true;
            } catch (\Throwable $e) {
                Log::warning('Notification e-mail failed: ' . $e->getMessage());
                $out['email'] = false;
            }
        }

        return $out;
    }

    /** notes value on a message staff typed to one member (Notifications → Send). */
    public const DIRECT = 'direct_message';

    /** notes value when staff ticked only 🔔 App: never e-mailed. */
    public const NO_MAIL = 'app_only';

    /** Only the important types go out by e-mail (config mail.notify_types), plus staff's direct messages. */
    public static function mailWanted(Notification $n): bool
    {
        if ($n->notes === self::NO_MAIL) {
            return false;
        }

        return $n->notes === self::DIRECT || in_array($n->type, (array) config('mail.notify_types', []), true);
    }

    /** Can this person get library e-mail? (real address + they did not switch e-mail off) */
    public static function canEmail(\App\Models\User $user): bool
    {
        return $user->email && ! self::isTestAddress($user->email)
            && ($user->preference?->email_notifications ?? true);
    }

    /** Send a staff-written message by e-mail only (no in-app row). */
    public static function emailOnly(\App\Models\User $user, string $title, string $message, string $type, ?string $link): bool
    {
        if (! self::mailReady() || ! self::canEmail($user)) {
            return false;
        }
        try {
            Mail::to($user->email, $user->name)->queue(new LibraryNotificationMail(
                new Notification(['title' => $title, 'message' => $message, 'type' => $type, 'link' => $link]),
                $user->name,
            ));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Staff e-mail failed: ' . $e->getMessage());

            return false;
        }
    }

    /** False while MAIL_MAILER is "log"/"array": nothing would really be sent. */
    public static function mailReady(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', null, ''], true);
    }

    public static function appUrl(string $path): string
    {
        return str_starts_with($path, 'http') ? $path : rtrim((string) config('app.frontend_url'), '/') . '/' . ltrim($path, '/');
    }

    private function telegramText(Notification $n): string
    {
        $icon = match ($n->type) {
            'overdue' => '🔴',
            'due_soon' => '⏰',
            'reservation' => '📗',
            'payment' => '💳',
            default => '🔔',
        };

        return $icon . ' <b>' . e((string) $n->title) . "</b>\n" . e((string) $n->message);
    }

    /** Test / reserved addresses never receive mail (.local, .test, example.com/org/net). */
    public static function isTestAddress(string $email): bool
    {
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));

        return $domain === '' || str_ends_with($domain, '.local') || str_ends_with($domain, '.test')
            || in_array($domain, ['example.com', 'example.org', 'example.net'], true);
    }
}
