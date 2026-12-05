<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Services\NotificationDelivery;
use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramClient;
use Illuminate\Http\Request;

class TelegramController extends Controller
{
    /** POST /telegram/webhook (production): Telegram sends updates here; checked with the secret header. */
    public function webhook(Request $request, TelegramBot $bot)
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_if($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        try {
            $bot->handle($request->all());
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => true]); // always 200, or Telegram retries forever
    }

    /** GET /auth/telegram: is my account linked? */
    public function status(Request $request)
    {
        $u = $request->user();

        return response()->json([
            'enabled'   => TelegramClient::make()->enabled() && config('services.telegram.username'),
            'linked'    => (bool) $u->telegram_chat_id,
            // 05/12: false for members while the bot is staff-only (the card hides Telegram)
            'for_me'    => TelegramBot::allowedFor($u),
            'username'  => $u->telegram_username,
            'linked_at' => $u->telegram_linked_at,
            'bot'       => ltrim((string) config('services.telegram.username'), '@'),
            'email_ready' => NotificationDelivery::mailReady(),
        ]);
    }

    /** POST /auth/telegram/link: a one-time t.me link that connects this account. */
    public function link(Request $request)
    {
        abort_unless(TelegramClient::make()->enabled() && config('services.telegram.username'), 503, __('account.TELEGRAM_OFF'));
        abort_unless(TelegramBot::allowedFor($request->user()), 403, __('account.TELEGRAM_STAFF_ONLY'));

        return response()->json(TelegramBot::newLinkCode($request->user()));
    }

    /** DELETE /auth/telegram */
    public function unlink(Request $request)
    {
        $request->user()->forceFill([
            'telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null,
            'telegram_link_code' => null, 'telegram_link_expires_at' => null,
        ])->save();

        return response()->json(['message' => __('account.TELEGRAM_UNLINKED')]);
    }

    /** POST /auth/notify-test: send myself a test message on every channel that is set up. */
    public function test(Request $request, NotificationDelivery $delivery)
    {
        // Not saved as a real notification, so nothing is left in the bell.
        $n = new Notification([
            'user_id' => $request->user()->id,
            'title'   => __('account.TEST_TITLE'),
            'message' => __('account.TEST_BODY', ['time' => now()->format('H:i d/m/Y')]),
            'type'    => 'system',
            'link'    => '/profile',
        ]);
        $n->setRelation('user', $request->user());

        return response()->json($delivery->deliver($n));
    }
}
