<?php

namespace App\Console\Commands;

use App\Models\BookCopy;
use App\Models\BorrowTransaction;
use App\Models\Fine;
use App\Models\Member;
use App\Models\MembershipType;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OverdueFineService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * 05/12: 4 ready-made test people, each in the state one test needs. Run it again any time
 * to put them back to the start (it only touches these 4 — student IDs TEST-000x).
 * Password for all: Test@1234!  (e-mails are Gmail "+" aliases of the owner's address)
 */
class TestKit extends Command
{
    protected $signature = 'demo:test-kit';

    protected $description = 'Create / reset 4 test people (card OK, card not linked, external new, overdue)';

    public const PASSWORD = 'Test@1234!';

    private const PEOPLE = [
        'T1' => ['sid' => 'TEST-0001', 'name' => 'តេស្ត កាតល្អ',        'email' => 'csam26176+t1@gmail.com', 'type' => 'student',  'card' => true,  'source' => 'import',   'verified' => true],
        'T2' => ['sid' => 'TEST-0002', 'name' => 'តេស្ត កាតមិនភ្ជាប់',   'email' => 'csam26176+t2@gmail.com', 'type' => 'student',  'card' => false, 'source' => 'import',   'verified' => true],
        'T3' => ['sid' => null,        'name' => 'តេស្ត អ្នកខាងក្រៅថ្មី', 'email' => 'csam26176+t3@gmail.com', 'type' => 'external', 'card' => false, 'source' => 'register', 'verified' => false],
        'T4' => ['sid' => 'TEST-0004', 'name' => 'តេស្ត ហួសកំណត់',      'email' => 'csam26176+t4@gmail.com', 'type' => 'student',  'card' => true,  'source' => 'import',   'verified' => true, 'late' => 10],
    ];

    public function handle(OverdueFineService $fines): int
    {
        // The door must take school cards for tests T1/T2/T4
        Setting::set('school_card_enabled', true, 'boolean', 'visit_settings');

        $role = Role::firstOrCreate(['name' => 'member']);
        $password = Hash::make(self::PASSWORD);
        $rows = [];

        foreach (self::PEOPLE as $key => $p) {
            [$member, $note] = DB::transaction(function () use ($p, $role, $password, $fines) {
                $user = User::withTrashed()->where('email', $p['email'])->first() ?? new User(['email' => $p['email']]);
                $user->fill(['name' => $p['name'], 'role_id' => $role->id, 'status' => 'active', 'phone' => null]);
                $user->forceFill(['password' => $password, 'must_change_password' => false, 'email_verified_at' => now(), 'deleted_at' => null])->save();

                $member = Member::withTrashed()->where('user_id', $user->id)->first() ?? new Member([
                    'user_id'       => $user->id,
                    'membership_no' => $this->membershipNo(),
                    'join_date'     => now(),
                ]);
                $member->fill([
                    'student_id'       => $p['sid'],
                    'source'           => $p['source'],
                    'has_school_card'  => $p['card'],
                    'class_name'       => $p['sid'] ? 'TEST-Y1' : null,
                    'membership_type'  => $p['type'],
                    'max_borrow_limit' => (int) (MembershipType::where('code', $p['type'])->value('max_books') ?? 1),
                    'status'           => 'active',
                    'expiry_date'      => null,
                    'remarks'          => 'TEST (demo:test-kit)',
                ]);
                $member->forceFill([
                    'deleted_at'          => null,
                    'borrow_verified_at'  => $p['verified'] ? now() : null,
                    'borrow_verified_by'  => null,
                    'borrow_verified_via' => $p['verified'] ? 'staff' : null,
                    'deposit_status'      => 'none',
                    'deposit_amount'      => 0,
                ])->save();

                // Start clean: give back their books, clear their unpaid fines
                foreach (BorrowTransaction::with('bookCopy')->where('member_id', $member->id)->whereIn('status', ['borrowed', 'overdue'])->get() as $loan) {
                    $loan->update(['status' => 'returned', 'return_date' => now()]);
                    if ($loan->bookCopy && $loan->bookCopy->status === 'borrowed') {
                        $loan->bookCopy->update(['status' => 'available']);
                        $loan->bookCopy->book()->increment('available_qty');
                    }
                }
                Fine::whereIn('borrow_id', BorrowTransaction::where('member_id', $member->id)->pluck('id'))
                    ->where('status', 'unpaid')->update(['status' => 'waived', 'notes' => 'TEST reset']);

                $note = '';
                if (! empty($p['late'])) {
                    $copy = BookCopy::where('status', 'available')->inRandomOrder()->lockForUpdate()->first();
                    if ($copy) {
                        $due = now()->startOfDay()->subDays($p['late']);
                        $loan = BorrowTransaction::create([
                            'book_copy_id' => $copy->id, 'member_id' => $member->id,
                            'borrow_date' => $due->copy()->subDays(14), 'due_date' => $due,
                            'status' => 'overdue', 'renewed_count' => 0, 'notes' => 'TEST overdue loan',
                        ]);
                        $copy->update(['status' => 'borrowed']);
                        $copy->book()->decrement('available_qty');
                        $fine = $fines->accrue($loan->fresh(['member', 'bookCopy.book']));
                        $note = $p['late'] . ' days late · fine ' . number_format((float) ($fine?->amount ?? 0)) . '៛';
                    } else {
                        $note = 'no free book copy for the overdue test';
                    }
                }

                return [$member, $note];
            });

            $rows[] = [$key, $p['name'], $p['email'], $p['sid'] ?? '—', $member->membership_no, $note];
        }

        $this->table(['Test', 'Name', 'Login e-mail', 'School card QR', 'Membership no', 'Note'], $rows);
        $this->info('Password for all: ' . self::PASSWORD . '   ·   Run again to reset them.');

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
