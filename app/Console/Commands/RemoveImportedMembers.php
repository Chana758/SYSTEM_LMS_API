<?php

namespace App\Console\Commands;

use App\Models\BorrowTransaction;
use App\Models\Fine;
use App\Models\Member;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 05/12: remove members that came from the Excel import (test data), so a clean list can be imported.
 * Without --force it only shows what would happen. Members with a book still out or an unpaid
 * fine are kept. History stays (soft delete); student ID and e-mail are freed for re-import.
 */
class RemoveImportedMembers extends Command
{
    protected $signature = 'members:remove-imported
        {--force : really delete (otherwise only a preview)}
        {--include-busy : test data only: return their books and waive their fines first}
        {--all : every member (any source), not only imported ones — staff accounts are never touched}';

    protected $description = 'Remove members whose source is "import" (keeps those with loans out or unpaid fines)';

    public function handle(): int
    {
        $members = Member::with('user')
            ->when(! $this->option('all'), fn ($q) => $q->where('source', 'import'))
            ->whereHas('user.role', fn ($q) => $q->where('name', 'member'))
            ->get();
        if ($members->isEmpty()) {
            $this->info('No imported members.');

            return self::SUCCESS;
        }

        $kept = [];
        $remove = [];
        foreach ($members as $m) {
            $out = BorrowTransaction::where('member_id', $m->id)->whereIn('status', ['borrowed', 'overdue'])->count();
            $fines = Fine::where('status', 'unpaid')->whereHas('borrow', fn ($q) => $q->where('member_id', $m->id))->count();
            if (($out || $fines) && ! $this->option('include-busy')) {
                $kept[] = [$m->membership_no, $m->user?->name, "{$out} book(s) out, {$fines} unpaid fine(s)"];
            } else {
                $remove[] = $m;
            }
        }

        $this->table(['Membership no', 'Name', 'Student ID'], array_map(fn ($m) => [$m->membership_no, $m->user?->name, $m->student_id], $remove));
        $this->info(count($remove) . ' imported member(s) to remove.');
        if ($kept) {
            $this->warn(count($kept) . ' kept (return the books / settle the fines first):');
            $this->table(['Membership no', 'Name', 'Why kept'], $kept);
        }

        if (! $this->option('force')) {
            $this->line('Preview only. Run again with --force to delete.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($remove) {
            foreach ($remove as $m) {
                if ($this->option('include-busy')) {
                    // Test data: put the books back on the shelf and cancel what they owe
                    $loans = BorrowTransaction::with('bookCopy')->where('member_id', $m->id)->whereIn('status', ['borrowed', 'overdue'])->get();
                    foreach ($loans as $loan) {
                        $loan->update(['status' => 'returned', 'return_date' => now()]);
                        if ($loan->bookCopy) {
                            $loan->bookCopy->update(['status' => 'available']);
                            $loan->bookCopy->book()->increment('available_qty');
                        }
                    }
                    Fine::where('status', 'unpaid')->whereHas('borrow', fn ($q) => $q->where('member_id', $m->id))
                        ->update(['status' => 'waived', 'waived_at' => now(), 'notes' => 'Test member removed']);
                }
                $user = $m->user;
                // Free the unique values so the clean list can use them again
                $m->forceFill(['student_id' => null, 'membership_no' => $m->membership_no . '-DEL' . $m->id])->save();
                $m->delete();
                if ($user) {
                    $user->tokens()->delete();
                    $user->forceFill(['email' => null, 'phone' => null, 'qr_login_token' => null])->save();
                    $user->delete();
                }
            }
        });

        $this->info('Removed ' . count($remove) . ' imported member(s).');

        return self::SUCCESS;
    }
}
