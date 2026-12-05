<?php

namespace App\Console\Commands;

use App\Models\BookCopy;
use App\Models\BorrowTransaction;
use App\Models\Member;
use App\Services\OverdueFineService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 05/12 (testing): make a member's loan overdue by N days, so fines and payments can be tried.
 * Uses the member's current loan; if there is none, lends one available copy first.
 *   php artisan demo:make-overdue MEM-2026-123456 --days=10   (or a student ID, e-mail or phone)
 */
class MakeOverdue extends Command
{
    protected $signature = 'demo:make-overdue {member : membership number, student ID, e-mail or phone} {--days=10 : days late}';

    protected $description = 'Testing: make one member\'s loan overdue by N days (lends a book first if needed)';

    public function handle(OverdueFineService $fines): int
    {
        $key = strtoupper(trim($this->argument('member')));
        $days = max(1, (int) $this->option('days'));

        $member = Member::with('user')
            ->where(fn ($q) => $q->whereRaw('UPPER(membership_no) = ?', [$key])
                ->orWhereRaw('UPPER(student_id) = ?', [$key])
                ->orWhereHas('user', fn ($u) => $u->whereRaw('UPPER(email) = ?', [$key])->orWhere('phone', trim($this->argument('member')))))
            ->first();
        if (! $member) {
            $this->error("No member with membership number / student ID / e-mail / phone {$key}");

            return self::FAILURE;
        }

        $loan = DB::transaction(function () use ($member, $days) {
            $loan = BorrowTransaction::where('member_id', $member->id)->whereIn('status', ['borrowed', 'overdue'])->latest('id')->first();

            if (! $loan) {
                $copy = BookCopy::where('status', 'available')->inRandomOrder()->lockForUpdate()->first();
                if (! $copy) {
                    return null;
                }
                $loan = BorrowTransaction::create([
                    'book_copy_id'  => $copy->id,
                    'member_id'     => $member->id,
                    'borrow_date'   => now(),
                    'due_date'      => now(),
                    'status'        => 'borrowed',
                    'renewed_count' => 0,
                    'notes'         => 'TEST loan (demo:make-overdue)',
                ]);
                $copy->update(['status' => 'borrowed']);
                $copy->book()->decrement('available_qty');
            }

            $due = now()->startOfDay()->subDays($days);
            $loan->update(['due_date' => $due, 'borrow_date' => $due->copy()->subDays(14), 'status' => 'overdue']);

            return $loan;
        });

        if (! $loan) {
            $this->error('No available copy to lend.');

            return self::FAILURE;
        }

        $fine = $fines->accrue($loan->fresh(['member', 'bookCopy.book']));
        $this->info(sprintf('%s — «%s» due %s (%d days late), fine %s៛',
            $member->user?->name, $loan->bookCopy?->book?->title, $loan->fresh()->due_date->format('d/m/Y'), $days,
            number_format((float) ($fine?->amount ?? 0))));

        return self::SUCCESS;
    }
}
