<?php

namespace App\Services;

use App\Models\BorrowTransaction;
use App\Models\Fine;
use App\Models\Member;
use App\Models\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 05/12: the overdue fine is charged while the book is still out (not only when it comes back).
 * One unpaid "overdue" fine per loan grows every day: days late × fine per day of the member's type.
 * If part was already paid or waived, only the difference is charged, so nothing is counted twice.
 */
class OverdueFineService
{
    /** Bring one loan's overdue fine up to date (until $until, default today). Returns the fine or null. */
    public function accrue(BorrowTransaction $borrow, ?Carbon $until = null, bool $notify = false): ?Fine
    {
        $until = ($until ?? now())->copy()->startOfDay();
        $days = max(0, (int) Carbon::parse($borrow->due_date)->startOfDay()->diffInDays($until, false));
        if ($days <= 0) {
            return null;
        }

        $member = $borrow->member ?? Member::find($borrow->member_id);
        $perDay = (int) ($member?->loanRules()['fine_per_day'] ?? 500);
        if ($perDay <= 0) {
            return null;
        }

        $total = $days * $perDay;

        return DB::transaction(function () use ($borrow, $total, $days, $notify, $member) {
            $fines = Fine::where('borrow_id', $borrow->id)->where('reason', 'overdue')->lockForUpdate()->get();
            $settled = (float) $fines->whereIn('status', ['paid', 'waived'])->sum('amount');
            $open = $fines->firstWhere('status', 'unpaid');
            $due = max(0, $total - $settled);

            if ($open) {
                if ((float) $open->amount !== (float) $due && $due > 0) {
                    $open->update(['amount' => $due, 'notes' => $this->note($days)]);
                }

                return $open;
            }

            if ($due <= 0) {
                return null;
            }

            $fine = Fine::create([
                'borrow_id' => $borrow->id,
                'amount'    => $due,
                'reason'    => 'overdue',
                'status'    => 'unpaid',
                'notes'     => $this->note($days),
            ]);

            if ($notify && $member?->user_id) {
                Notification::create([
                    'user_id' => $member->user_id,
                    'title'   => 'ពិន័យហួសកំណត់',
                    'message' => sprintf('សៀវភៅ «%s» ហួសកំណត់ %d ថ្ងៃ។ ពិន័យ %s៛ (កើនរាល់ថ្ងៃរហូតដល់សង)។',
                        $borrow->bookCopy?->book?->title ?? '—', $days, number_format($due)),
                    'type'    => 'fine',
                    'link'    => '/my-fines',
                    'is_read' => false,
                    'sent_at' => now(),
                ]);
            }

            return $fine;
        });
    }

    /** Every late loan of one member (used when the desk scans the card). */
    public function accrueForMember(Member $member): void
    {
        foreach ($this->lateLoans()->where('member_id', $member->id)->get() as $borrow) {
            $this->accrue($borrow);
        }
    }

    /**
     * 05/12: after the admin changes a fine per day, bring every book still out late to the new
     * rate at once (no notifications). Fines of books already returned keep their amount.
     */
    public function recalcOpen(?array $typeCodes = null): int
    {
        $count = 0;
        $this->lateLoans()
            ->when($typeCodes, fn ($q) => $q->whereHas('member', fn ($m) => $m->whereIn('membership_type', $typeCodes)))
            ->with('member')
            ->chunkById(200, function ($loans) use (&$count) {
                foreach ($loans as $borrow) {
                    if ($this->accrue($borrow)) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /** Every late loan in the library (nightly job). Returns how many fines were touched. */
    public function accrueAll(): int
    {
        $count = 0;
        $this->lateLoans()->with('member', 'bookCopy.book:id,title')->chunkById(200, function ($loans) use (&$count) {
            foreach ($loans as $borrow) {
                if ($this->accrue($borrow, null, true)) {
                    $count++;
                }
            }
        });

        return $count;
    }

    private function lateLoans()
    {
        return BorrowTransaction::whereIn('status', ['borrowed', 'overdue'])
            ->where('due_date', '<', now()->startOfDay());
    }

    private function note(int $days): string
    {
        return "Overdue {$days} day(s), updated " . now()->format('d/m/Y');
    }
}
