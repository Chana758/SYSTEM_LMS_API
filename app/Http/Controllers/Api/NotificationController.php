<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\NotificationRequest;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationDelivery;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /** List the logged-in user's notifications with type, read and search filters. */
    public function index(Request $request)
    {
        $query = Notification::where('user_id', $request->user()->id)->latest();

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('is_read')) {
            $query->where('is_read', filter_var($request->is_read, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn ($q) => $q->where('title', 'like', "%{$s}%")->orWhere('message', 'like', "%{$s}%"));
        }
        $this->applyExclude($query, $request);

        return response()->json($query->paginate($request->get('per_page', 15)));
    }

    /** Return the unread count, in total and grouped by type. */
    public function unreadCount(Request $request)
    {
        $query = Notification::where('user_id', $request->user()->id)->where('is_read', false);
        $this->applyExclude($query, $request);

        $byType = $query->selectRaw('type, COUNT(*) as c')->groupBy('type')->pluck('c', 'type');

        return response()->json([
            'count'   => (int) $byType->sum(),
            'by_type' => $byType,
        ]);
    }

    /** Skip muted types sent by the client as exclude_types[]=fine&exclude_types[]=system. */
    private function applyExclude($query, Request $request): void
    {
        $exclude = array_filter((array) $request->input('exclude_types', []));
        if ($exclude) {
            $query->whereNotIn('type', $exclude);
        }
    }

    /** Show one notification and mark it as read. */
    public function show(Request $request, Notification $notification)
    {
        $this->authorizeOwner($request, $notification);

        if (!$notification->is_read) {
            $notification->update(['is_read' => true, 'read_at' => now()]);
        }

        return response()->json($notification);
    }

    /** Mark one notification as read. */
    public function markRead(Request $request, Notification $notification)
    {
        $this->authorizeOwner($request, $notification);
        $notification->update(['is_read' => true, 'read_at' => now()]);

        return response()->json(['message' => 'Marked as read.', 'data' => $notification->fresh()]);
    }

    /** Mark all of the logged-in user's notifications as read. */
    public function markAllRead(Request $request)
    {
        Notification::where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    /** Delete one notification. */
    public function destroy(Request $request, Notification $notification)
    {
        $this->authorizeOwner($request, $notification);
        $notification->delete();

        return response()->json(['message' => 'Notification deleted.']);
    }

    /** Send a notification to one user, or broadcast it to all members (staff). */
    public function store(NotificationRequest $request)
    {
        $validated = $request->validated();
        // 05/12: 🔔 app and/or 📧 e-mail. Old clients send no channels: one member = both, everyone = app.
        $channels = $validated['channels'] ?? ($validated['broadcast'] ? ['app'] : ['app', 'email']);
        $toApp = in_array('app', $channels, true);
        $toMail = in_array('email', $channels, true);
        $mailReady = NotificationDelivery::mailReady();
        $title = $validated['title'];
        $message = $validated['message'];
        $type = $validated['type'];
        $link = $validated['link'] ?? null;

        if ($toMail && ! $mailReady) {
            return response()->json(['message' => __('account.MAIL_OFF')], 422);
        }

        if ($validated['broadcast']) {
            $now = now();
            $inApp = 0;
            $mailed = 0;
            $noEmail = 0;
            $skipped = 0;
            $max = (int) config('mail.broadcast_max', 100);

            // chunkById keeps memory flat even with thousands of members
            User::whereHas('role', fn ($q) => $q->where('name', 'member'))
                ->with('preference')
                ->select('id', 'name', 'email')
                ->chunkById(500, function ($users) use ($toApp, $toMail, $title, $message, $type, $link, $now, $max, &$inApp, &$mailed, &$noEmail, &$skipped) {
                    if ($toApp) {
                        Notification::insert($users->map(fn ($u) => [
                            'user_id'    => $u->id,
                            'title'      => $title,
                            'message'    => $message,
                            'type'       => $type,
                            'link'       => $link,
                            'is_read'    => false,
                            'sent_at'    => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ])->all());
                        $inApp += $users->count();
                    }
                    if ($toMail) {
                        foreach ($users as $u) {
                            if (! NotificationDelivery::canEmail($u)) {
                                $noEmail++;
                            } elseif ($mailed >= $max) {
                                $skipped++; // Gmail has a daily limit, shared with other projects
                            } elseif (NotificationDelivery::emailOnly($u, $title, $message, $type, $link)) {
                                $mailed++;
                            } else {
                                $noEmail++;
                            }
                        }
                    }
                });

            return response()->json([
                'message' => self::summary($toApp ? $inApp : null, $toMail ? $mailed : null, $noEmail, $skipped, $max),
                'in_app' => $inApp, 'emailed' => $mailed, 'no_email' => $noEmail, 'skipped' => $skipped,
            ], 201);
        }

        $user = User::with('preference')->findOrFail($validated['user_id']);
        $notification = null;
        $mailed = 0;

        if ($toApp) {
            // e-mail (if ticked) goes out from the Notification "created" hook after the response
            $notification = Notification::create([
                'user_id' => $user->id,
                'title'   => $title,
                'message' => $message,
                'type'    => $type,
                'link'    => $link,
                'is_read' => false,
                'sent_at' => now(),
                'notes'   => $toMail ? NotificationDelivery::DIRECT : NotificationDelivery::NO_MAIL,
            ]);
            $mailed = $toMail && NotificationDelivery::canEmail($user) ? 1 : 0;
        } elseif ($toMail) {
            $mailed = NotificationDelivery::emailOnly($user, $title, $message, $type, $link) ? 1 : 0;
        }

        return response()->json([
            'message' => self::summary($toApp ? 1 : null, $toMail ? $mailed : null, $toMail && ! $mailed ? 1 : 0, 0, 0),
            'data' => $notification,
        ], 201);
    }

    /** "🔔 App: 120 · 📧 Email: 80 (40 គ្មាន Email)" */
    private static function summary(?int $app, ?int $mail, int $noEmail, int $skipped, int $max): string
    {
        $parts = [];
        if ($app !== null) {
            $parts[] = "🔔 App: {$app}";
        }
        if ($mail !== null) {
            $p = "📧 Email: {$mail}";
            if ($noEmail) {
                $p .= ' (' . __('account.MAIL_NONE', ['n' => $noEmail]) . ')';
            }
            if ($skipped) {
                $p .= ' — ' . __('account.MAIL_LIMIT', ['n' => $skipped, 'max' => $max]);
            }
            $parts[] = $p;
        }

        return implode(' · ', $parts);
    }

    /** Abort with 403 unless the logged-in user owns the notification. */
    private function authorizeOwner(Request $request, Notification $notification): void
    {
        if ((int) $notification->user_id !== (int) $request->user()->id) {
            abort(403, 'You are not authorized to access this notification.');
        }
    }
}