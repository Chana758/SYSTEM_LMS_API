<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 05/12: old accounts were saved before phones were normalized (+855 97… vs 097…).
 * Without --force it only shows what would change. Two accounts that end up with the same
 * number are reported and left as they are, for staff to decide.
 */
class NormalizePhones extends Command
{
    protected $signature = 'members:normalize-phones {--force : really save (otherwise only a preview)}';

    protected $description = 'Rewrite saved phone numbers in one form (+855 97… → 097…) and report duplicates';

    public function handle(): int
    {
        $users = User::withTrashed()->whereNotNull('phone')->where('phone', '!=', '')->get(['id', 'name', 'email', 'phone', 'deleted_at']);

        $byNumber = [];
        foreach ($users as $u) {
            $byNumber[Phone::normalize($u->getRawOriginal('phone'))][] = $u;
        }

        $changes = [];
        $clashes = [];
        foreach ($byNumber as $number => $group) {
            $live = array_values(array_filter($group, fn ($u) => ! $u->deleted_at));
            if (count($live) > 1) {
                $clashes[] = [$number, implode(', ', array_map(fn ($u) => "#{$u->id} {$u->name}", $live))];
                continue;
            }
            foreach ($group as $u) {
                if ($u->getRawOriginal('phone') !== $number) {
                    $changes[] = [$u->id, $u->name, $u->getRawOriginal('phone'), $number];
                }
            }
        }

        $this->table(['ID', 'Name', 'Saved now', 'Will be'], $changes);
        if ($clashes) {
            $this->warn('Same number on more than one account (left unchanged, check by hand):');
            $this->table(['Number', 'Accounts'], $clashes);
        }

        if (! $this->option('force')) {
            $this->info(count($changes) . ' to change. Preview only: run again with --force to save.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes) {
            foreach ($changes as [$id, , , $number]) {
                DB::table('users')->where('id', $id)->update(['phone' => $number]);
            }
        });
        $this->info(count($changes) . ' phone number(s) saved in the new form.');

        return self::SUCCESS;
    }
}
