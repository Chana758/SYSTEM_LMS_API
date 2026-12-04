<?php

namespace App\Services;

use App\Models\BorrowTransaction;
use App\Models\Member;

/**
 * L1: one place that says whether a member may borrow now.
 * Used by the desk scanner (member card), the borrow API and later self-checkout.
 *
 * Checks, in order: account (AccountStatusService::borrowBlock), unpaid fines,
 * and how many books are already out against the membership type's max_books.
 * Loan length and renewals (A5) are still read by BorrowController.
 */
class LoanPolicy
{
    public function __construct(private AccountStatusService $accountStatus) {}

    /** Numbers the desk shows next to the member's name. */
    public function summary(Member $member): array
    {
        $rules = $member->loanRules();
        $active = $this->activeLoans($member);

        $overdue = BorrowTransaction::where('member_id', $member->id)
            ->where(fn ($q) => $q->where('status', 'overdue')
                ->orWhere(fn ($q2) => $q2->where('status', 'borrowed')->where('due_date', '<', now())))
            ->count();

        $unpaid = (float) $member->fines()->where('fines.status', 'unpaid')->sum('fines.amount');

        return [
            'active_loans'     => $active,
            'max_books'        => (int) $rules['max_books'],
            'loan_days'        => (int) $rules['loan_days'],
            'overdue'          => $overdue,
            'unpaid_fines_khr' => $unpaid,
            // Fine still growing on books not back yet (charged for real when returned)
            'accruing_fines_khr' => $this->accruingFines($member, (int) $rules['fine_per_day']),
            'refusal'          => $this->refusal($member, $active, $unpaid),
        ];
    }

    /** Reason this member may not borrow one more book, or null. */
    public function refusal(Member $member, ?int $active = null, ?float $unpaid = null): ?array
    {
        if ($block = $this->accountStatus->borrowBlock($member)) {
            return $block;
        }

        // 05/12: a book past its due date must come back before a new one goes out
        if ($late = $this->oldestOverdue($member)) {
            return [
                'code'    => 'OVERDUE_BOOK',
                'message' => __('loan.OVERDUE_BOOK', [
                    'title' => $late->bookCopy?->book?->title ?? '—',
                    'days'  => $late->days_late,
                ]),
            ];
        }

        $unpaid ??= (float) $member->fines()->where('fines.status', 'unpaid')->sum('fines.amount');
        if ($unpaid > 0) {
            return [
                'code'    => 'UNPAID_FINES',
                'message' => __('loan.UNPAID_FINES', ['amount' => number_format($unpaid)]),
            ];
        }

        $max = (int) $member->loanRules()['max_books'];
        $active ??= $this->activeLoans($member);
        if ($max > 0 && $active >= $max) {
            return [
                'code'    => 'MAX_BOOKS',
                'message' => __('loan.MAX_BOOKS', ['max' => $max]),
            ];
        }

        return null;
    }

    /** Loans past their due date (status may still say "borrowed" until the nightly job runs). */
    private function overdueQuery(Member $member)
    {
        return BorrowTransaction::where('member_id', $member->id)
            ->where(fn ($q) => $q->where('status', 'overdue')
                ->orWhere(fn ($q2) => $q2->where('status', 'borrowed')->where('due_date', '<', now()->startOfDay())));
    }

    /** The loan that is late the longest, with days_late set, or null. */
    public function oldestOverdue(Member $member): ?BorrowTransaction
    {
        $late = $this->overdueQuery($member)->with('bookCopy.book:id,title')->orderBy('due_date')->first();
        if ($late) {
            $late->days_late = max(1, (int) \Illuminate\Support\Carbon::parse($late->due_date)->startOfDay()->diffInDays(now()->startOfDay()));
        }

        return $late;
    }

    private function accruingFines(Member $member, int $perDay): float
    {
        if ($perDay <= 0) {
            return 0;
        }
        $today = now()->startOfDay();

        return (float) $this->overdueQuery($member)->get(['due_date'])->sum(
            fn ($b) => max(0, (int) \Illuminate\Support\Carbon::parse($b->due_date)->startOfDay()->diffInDays($today)) * $perDay
        );
    }

    private function activeLoans(Member $member): int
    {
        return BorrowTransaction::where('member_id', $member->id)
            ->whereIn('status', ['borrowed', 'overdue'])
            ->count();
    }
}
