<?php

namespace App\Services;

use App\Models\EbookPass;
use App\Models\EbookPlan;
use App\Models\Setting;
use App\Models\User;

/**
 * B8.3: the one place that decides who may read a paid e-book and what a pass costs them.
 *
 *  - Admin and librarian: every e-book, always free (no pass, no payment).
 *  - Free e-books: today's rules (active account + access_type).
 *  - Paid e-books: verified students and teachers free while "ebook_school_free" is on;
 *    everyone else needs a pass that is open now.
 *
 * "Verified" = type student or teacher, checked at the desk (or imported from the school list),
 * and membership not expired. Type "student" alone is only what someone chose at sign-up.
 *
 * Use for($user) once per request: it reads the setting, the member and the pass a single
 * time, so a list of 50 books costs the same queries as a list of 1.
 */
class EbookAccess
{
    public function __construct(private AccountStatusService $status)
    {
    }

    public function for(?User $user): EbookReader
    {
        if (! $user) {
            return new EbookReader(null, false, false, false);
        }

        if ($this->isStaff($user)) {
            return new EbookReader($user, true, false, false);
        }

        $schoolFree = $this->schoolFree() && $this->isVerifiedSchool($user);
        $hasPass = ! $schoolFree && EbookPass::where('user_id', $user->id)->current()->exists();

        return new EbookReader($user, false, $schoolFree, $hasPass);
    }

    public function isStaff(User $user): bool
    {
        return in_array($user->role?->name, ['admin', 'librarian'], true);
    }

    public function schoolFree(): bool
    {
        return (bool) Setting::get('ebook_school_free', true);
    }

    public function isVerifiedSchool(User $user): bool
    {
        $member = $user->member;

        return $member
            && in_array($member->membership_type, ['student', 'teacher'], true)
            && ! $this->status->needsBorrowCheck($member)
            && ! $this->status->isExpired($member);
    }

    /** Staff and (while the setting is on) verified school members never need a pass. */
    public function readsPaidFree(User $user): bool
    {
        return $this->isStaff($user) || ($this->schoolFree() && $this->isVerifiedSchool($user));
    }

    /**
     * What this user pays for a plan, always from the database.
     * School price only for verified students/teachers; everyone else pays the public price.
     *
     * @return array{amount_khr: int, tier: string}
     */
    public function priceFor(User $user, EbookPlan $plan): array
    {
        return $this->isVerifiedSchool($user)
            ? ['amount_khr' => (int) $plan->price_school_khr, 'tier' => 'school']
            : ['amount_khr' => (int) $plan->price_public_khr, 'tier' => 'public'];
    }
}
