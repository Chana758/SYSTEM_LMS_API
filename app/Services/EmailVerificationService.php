<?php

namespace App\Services;

use App\Mail\EmailCodeMail;
use App\Models\MembershipType;
use App\Models\User;
use App\Support\AuthSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Confirms that a new member owns the e-mail they signed up with (6-digit code, 15 minutes,
 * 5 tries). A confirmed e-mail on a school domain (Settings) makes the member "from this school"
 * and lets them borrow without the desk check (K2).
 */
class EmailVerificationService
{
    public const MINUTES = 15;
    public const MAX_ATTEMPTS = 5;

    /** Make and send a new code. Returns the code only when mail is not really sent (local testing). */
    public function send(User $user): array
    {
        $code = (string) random_int(100000, 999999);

        $user->forceFill([
            'email_code'            => hash('sha256', $code),
            'email_code_expires_at' => now()->addMinutes(self::MINUTES),
            'email_code_attempts'   => 0,
        ])->save();

        $sent = false;
        if (NotificationDelivery::isTestAddress((string) $user->email)) {
            return ['sent' => false, 'debug_code' => config('app.debug') ? $code : null, 'minutes' => self::MINUTES];
        }
        try {
            Mail::to($user->email, $user->name)->send(new EmailCodeMail($code, $user->name));
            $sent = true;
        } catch (\Throwable $e) {
            Log::warning('Email code not sent: ' . $e->getMessage());
        }

        // With MAIL_MAILER=log nothing leaves the server: show the code on screen, but only in debug.
        $realMail = ! in_array(config('mail.default'), ['log', 'array'], true);

        return [
            'sent'       => $sent && $realMail,
            'debug_code' => (! $realMail && config('app.debug')) ? $code : null,
            'minutes'    => self::MINUTES,
        ];
    }

    /** Check a code. Returns null on success, or an error code. */
    public function verify(User $user, string $code): ?string
    {
        if ($user->email_verified_at) {
            return null;
        }
        if (! $user->email_code || ! $user->email_code_expires_at || $user->email_code_expires_at->isPast()) {
            return 'EMAIL_CODE_EXPIRED';
        }
        if ($user->email_code_attempts >= self::MAX_ATTEMPTS) {
            return 'EMAIL_CODE_LOCKED';
        }
        if (! hash_equals($user->email_code, hash('sha256', trim($code)))) {
            $user->forceFill(['email_code_attempts' => $user->email_code_attempts + 1])->save();

            return 'EMAIL_CODE_WRONG';
        }

        DB::transaction(function () use ($user) {
            $user->forceFill([
                'email_verified_at'     => now(),
                'email_code'            => null,
                'email_code_expires_at' => null,
                'email_code_attempts'   => 0,
            ])->save();

            $this->applySchoolDomain($user);
        });

        return null;
    }

    /** K2: confirmed school e-mail = member of this school, trusted for borrowing. */
    public function applySchoolDomain(User $user): void
    {
        $member = $user->member()->first();
        $type = AuthSettings::schoolTypeForEmail((string) $user->email);

        if (! $member || ! $type || $member->borrow_verified_at) {
            return;
        }
        if (! MembershipType::where('code', $type)->where('is_active', true)->exists()) {
            return;
        }

        $member->update([
            'membership_type'     => $type,
            'max_borrow_limit'    => (int) MembershipType::where('code', $type)->value('max_books'),
            'borrow_verified_at'  => now(),
            'borrow_verified_via' => 'school_email',
        ]);

        // Signed up as "external" but the e-mail proves otherwise: no deposit owed.
        if ($member->deposit_status === 'unpaid') {
            $member->update(['deposit_status' => 'none', 'deposit_amount' => 0]);
        }
    }
}
