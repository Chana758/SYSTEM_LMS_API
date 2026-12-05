<?php

namespace App\Services\Telegram;

use App\Models\BorrowTransaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The library's Telegram bot.
 * - /start <code>  link this chat to the account that asked for the code in the app (Profile)
 * - /books         books I have now and their due dates
 * - /fines         unpaid fines
 * - /stop          stop messages (unlink)
 * Library notifications (due soon, overdue, reservation ready, payment received…) are pushed by
 * NotificationDelivery when a Notification row is created.
 */
class TelegramBot
{
    public const CODE_MINUTES = 15;

    public function __construct(private TelegramClient $client) {}

    /** A one-time code for t.me/<bot>?start=<code>. Only its hash is stored. */
    public static function newLinkCode(User $user): array
    {
        $code = Str::random(32);
        $user->forceFill([
            'telegram_link_code' => hash('sha256', $code),
            'telegram_link_expires_at' => now()->addMinutes(self::CODE_MINUTES),
        ])->save();

        $bot = ltrim((string) config('services.telegram.username'), '@');

        return [
            'url' => "https://t.me/{$bot}?start={$code}",
            'bot' => $bot,
            'expires_at' => now()->addMinutes(self::CODE_MINUTES)->toIso8601String(),
        ];
    }

    /** 05/12: members may use the bot only when TELEGRAM_FOR_MEMBERS=true; staff always. */
    public static function allowedFor(?User $user): bool
    {
        return $user && ($user->role?->name !== 'member' || (bool) config('services.telegram.members'));
    }

    public function handle(array $update): void
    {
        $msg = $update['message'] ?? null;
        $chatId = isset($msg['chat']['id']) ? (string) $msg['chat']['id'] : null;
        $text = trim((string) ($msg['text'] ?? ''));

        if (! $chatId || $text === '') {
            return;
        }

        // Groups: only tell staff the group's id (for TELEGRAM_STAFF_CHAT_ID); never link a group to an account.
        if (($msg['chat']['type'] ?? '') !== 'private') {
            if (preg_match('/^\/(chatid|id)(@\w+)?$/i', $text)) {
                $this->client->send($chatId, "🆔 Chat ID របស់ក្រុមនេះ៖ <code>{$chatId}</code>\nដាក់ក្នុង <code>.env</code>៖\n<code>TELEGRAM_STAFF_CHAT_ID={$chatId}</code>");
            }

            return;
        }

        [$command, $arg] = array_pad(preg_split('/\s+/', $text, 2), 2, '');
        $command = strtolower(explode('@', $command)[0]);

        // A member account linked before the bot became staff-only: only /stop still works
        $linked = $this->userFor($chatId);
        if ($linked && ! self::allowedFor($linked) && ! in_array($command, ['/stop', '/unlink'], true)) {
            $this->client->send($chatId, self::staffOnlyText());

            return;
        }

        match ($command) {
            '/start' => $arg !== '' ? $this->link($chatId, $arg, $msg['from'] ?? []) : $this->welcome($chatId),
            '/books', '/mybooks' => $this->books($chatId),
            '/fines' => $this->fines($chatId),
            '/stop', '/unlink' => $this->unlink($chatId),
            default => $this->help($chatId),
        };
    }

    private function link(string $chatId, string $code, array $from): void
    {
        $user = User::where('telegram_link_code', hash('sha256', $code))
            ->where('telegram_link_expires_at', '>', now())
            ->first();

        if (! $user && ($linked = $this->userFor($chatId))) {
            $this->client->send($chatId, '✅ Telegram នេះបានភ្ជាប់ជាមួយ <b>' . e($linked->name) . "</b> រួចហើយ។\n\n" . $this->commands());

            return;
        }

        if (! $user) {
            $this->client->send($chatId, "⚠️ កូដនេះផុតកំណត់ ឬមិនត្រឹមត្រូវ។\nសូមចូល App → <b>ប្រវត្តិរូប</b> → ចុច <b>ភ្ជាប់ Telegram</b> ម្តងទៀត។\n\n<i>This link has expired. Tap “Connect Telegram” in your profile again.</i>");

            return;
        }

        if (! self::allowedFor($user)) {
            $this->client->send($chatId, self::staffOnlyText());

            return;
        }

        // One Telegram chat belongs to one account.
        User::where('telegram_chat_id', $chatId)->where('id', '!=', $user->id)
            ->update(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null]);

        $user->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_username' => isset($from['username']) ? mb_substr((string) $from['username'], 0, 64) : null,
            'telegram_linked_at' => now(),
            'telegram_link_code' => null,
            'telegram_link_expires_at' => null,
        ])->save();

        $name = e($user->name);
        $this->client->send($chatId, "✅ សួស្តី <b>{$name}</b>! គណនីបណ្ណាល័យរបស់អ្នកត្រូវបានភ្ជាប់ហើយ។\n\nអ្នកនឹងទទួលបានសារពេល៖\n• ជិតដល់ថ្ងៃសងសៀវភៅ ឬហួសកំណត់\n• សៀវភៅដែលកក់រួចរាល់\n• បានបង់ប្រាក់ពិន័យ/ប្រាក់កក់\n\n" . $this->commands());
    }

    private function welcome(string $chatId): void
    {
        $user = $this->userFor($chatId);
        if ($user) {
            $this->client->send($chatId, '👋 សួស្តី <b>' . e($user->name) . "</b>!\n\n" . $this->commands());

            return;
        }

        $this->client->send($chatId, "👋 សូមស្វាគមន៍មកកាន់ <b>" . e((string) config('app.name', 'Smart Nexus')) . "</b> Library Bot\n\nដើម្បីទទួលការរំលឹកពីបណ្ណាល័យ សូម៖\n1. ចូល App បណ្ណាល័យ\n2. ចូល <b>ប្រវត្តិរូប</b>\n3. ចុច <b>ភ្ជាប់ Telegram</b>\n\n<i>Open the library app → Profile → Connect Telegram.</i>");
    }

    private function books(string $chatId): void
    {
        $member = $this->userFor($chatId)?->member;
        if (! $member) {
            $this->notLinked($chatId);

            return;
        }

        $loans = BorrowTransaction::with('bookCopy.book:id,title')
            ->where('member_id', $member->id)
            ->whereIn('status', ['borrowed', 'overdue'])
            ->orderBy('due_date')
            ->limit(15)
            ->get();

        if ($loans->isEmpty()) {
            $this->client->send($chatId, '📚 អ្នកមិនមានសៀវភៅកំពុងខ្ចីទេ។');

            return;
        }

        $lines = $loans->map(function ($b) {
            $due = Carbon::parse($b->due_date);
            $late = $due->lt(today());
            $title = e((string) $b->bookCopy?->book?->title);

            return ($late ? '🔴' : '🟢') . " <b>{$title}</b>\n    សង៖ " . $due->format('d/m/Y') . ($late ? ' (ហួសកំណត់)' : '');
        })->implode("\n");

        $this->client->send($chatId, "📚 <b>សៀវភៅដែលអ្នកកំពុងខ្ចី</b> ({$loans->count()})\n\n{$lines}", $this->appButton('/my-borrows', 'មើលក្នុង App'));
    }

    private function fines(string $chatId): void
    {
        $member = $this->userFor($chatId)?->member;
        if (! $member) {
            $this->notLinked($chatId);

            return;
        }

        $fines = $member->fines()->where('fines.status', 'unpaid')->get(['fines.id', 'fines.amount', 'fines.reason']);
        if ($fines->isEmpty()) {
            $this->client->send($chatId, '✅ អ្នកមិនមានប្រាក់ពិន័យមិនទាន់បង់ទេ។');

            return;
        }

        $total = number_format((float) $fines->sum('amount'));
        $this->client->send($chatId, "💰 <b>ប្រាក់ពិន័យមិនទាន់បង់</b>: {$total}៛ ({$fines->count()})\n\nអ្នកអាចបង់តាម KHQR ក្នុង App។", $this->appButton('/my-fines', 'បង់តាម KHQR'));
    }

    private function unlink(string $chatId): void
    {
        $user = $this->userFor($chatId);
        if ($user) {
            $user->forceFill(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null])->save();
        }
        $this->client->send($chatId, '🔕 បានផ្តាច់។ អ្នកនឹងមិនទទួលសារពីបណ្ណាល័យទៀតទេ។ អាចភ្ជាប់វិញពី App → ប្រវត្តិរូប។');
    }

    private function help(string $chatId): void
    {
        $this->userFor($chatId) ? $this->client->send($chatId, $this->commands()) : $this->welcome($chatId);
    }

    private function notLinked(string $chatId): void
    {
        $this->client->send($chatId, "🔗 Telegram នេះមិនទាន់ភ្ជាប់ជាមួយគណនីបណ្ណាល័យទេ។\nApp → <b>ប្រវត្តិរូប</b> → <b>ភ្ជាប់ Telegram</b>");
    }

    private function commands(): string
    {
        return "ពាក្យបញ្ជា៖\n/books — សៀវភៅដែលខ្ញុំកំពុងខ្ចី\n/fines — ប្រាក់ពិន័យ\n/stop — ឈប់ទទួលសារ";
    }

    private function userFor(string $chatId): ?User
    {
        return User::with('member')->where('telegram_chat_id', $chatId)->first();
    }

    private function appButton(string $path, string $label): array
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        return [['text' => $label, 'url' => $base . $path]];
    }

    private static function staffOnlyText(): string
    {
        return "ℹ️ Bot នេះសម្រាប់បុគ្គលិកបណ្ណាល័យ។\nសមាជិកមើលការរំលឹក (ថ្ងៃសង ពិន័យ ការកក់) នៅក្នុង App → 🔔 ការជូនដំណឹង។\n\n<i>This bot is for library staff. Members see reminders in the app (🔔).</i>";
    }
}
