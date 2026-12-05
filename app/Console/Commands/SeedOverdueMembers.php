<?php

namespace App\Console\Commands;

use App\Models\BookCopy;
use App\Models\BorrowTransaction;
use App\Models\Member;
use App\Models\MembershipType;
use App\Models\Role;
use App\Models\User;
use App\Services\OverdueFineService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * 05/12: two test members with an overdue book each, to try fines + KHQR/cash payment at the desk.
 * Safe to run again: existing test members are reused and get a fresh overdue loan if they have none.
 * The student e-mail uses the school test domain; the external one is on example.com (never delivered).
 */
class SeedOverdueMembers extends Command
{
    protected $signature = 'demo:overdue-members';

    protected $description = 'Create 2 test members (student + external) with an overdue book each';

    private const PEOPLE = [
        ['email' => 'sok.pisal.0001@student.school.edu.kh', 'name' => 'សុខ ពិសាល', 'name_en' => 'Sok Pisal', 'type' => 'student',
            'student_id' => 'ST-2023-0001', 'class' => 'CS-Y3', 'days_late' => 12],
        ['email' => 'chan.sophy.test@example.com', 'name' => 'ចាន់ សុភី', 'name_en' => 'Chan Sophy', 'type' => 'external',
            'student_id' => null, 'class' => null, 'days_late' => 25],
    ];

    public function handle(OverdueFineService $fines): int
    {
        $role = Role::firstOrCreate(['name' => 'member']);
        $rows = [];

        foreach (self::PEOPLE as $p) {
            $result = DB::transaction(function () use ($p, $role) {
                $user = User::where('email', $p['email'])->first();
                if (! $user) {
                    $user = User::create([
                        'name'     => $p['name'],
                        'email'    => $p['email'],
                        'password' => Hash::make(Str::random(32)), // nobody logs in as them
                        'phone'    => null,
                        'role_id'  => $role->id,
                        'status'   => 'active',
                    ]);
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                $member = Member::where('user_id', $user->id)->first() ?? Member::create([
                    'user_id'          => $user->id,
                    'membership_no'    => $this->membershipNo(),
                    'source'           => 'staff',
                    'student_id'       => $p['student_id'],
                    'name_en'          => $p['name_en'],
                    'class_name'       => $p['class'],
                    'membership_type'  => $p['type'],
                    'max_borrow_limit' => (int) (MembershipType::where('code', $p['type'])->value('max_books') ?? 1),
                    'join_date'        => now()->subMonths(2),
                    'status'           => 'active',
                    'remarks'          => 'TEST member (demo:overdue-members)',
                ]);
                $member->forceFill(['borrow_verified_at' => $member->borrow_verified_at ?? now(), 'borrow_verified_via' => 'staff'])->save();

                $loan = BorrowTransaction::where('member_id', $member->id)->whereIn('status', ['borrowed', 'overdue'])->first();
                if (! $loan) {
                    $copy = BookCopy::with('book:id,title')->where('status', 'available')->inRandomOrder()->lockForUpdate()->first();
                    if (! $copy) {
                        return [$member, null, 'no available copy'];
                    }
                    $due = now()->startOfDay()->subDays($p['days_late']);
                    $loan = BorrowTransaction::create([
                        'book_copy_id' => $copy->id,
                        'member_id'    => $member->id,
                        'borrow_date'  => $due->copy()->subDays(14),
                        'due_date'     => $due,
                        'status'       => 'overdue',
                        'renewed_count'=> 0,
                        'notes'        => 'TEST overdue loan',
                    ]);
                    $copy->update(['status' => 'borrowed']);
                    $copy->book()->decrement('available_qty');
                }

                return [$member, $loan, null];
            });

            [$member, $loan, $problem] = $result;
            $fine = $loan ? $fines->accrue($loan->fresh(['member', 'bookCopy.book'])) : null;
            $rows[] = [
                $member->membership_no,
                $member->user?->name,
                $member->membership_type,
                $loan?->bookCopy?->book?->title ?? $problem,
                $loan ? $loan->due_date->format('d/m/Y') : '—',
                $fine ? number_format((float) $fine->amount) . '៛' : '—',
            ];
        }

        $this->table(['Membership no', 'Name', 'Type', 'Book', 'Due', 'Fine now'], $rows);
        $this->info('Scan page → type the membership number → pay the fine (cash or KHQR).');

        return self::SUCCESS;
    }

    private function membershipNo(): string
    {
        do {
            $no = 'MEM-' . date('Y') . '-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        } while (Member::where('membership_no', $no)->exists());

        return $no;
    }
}
