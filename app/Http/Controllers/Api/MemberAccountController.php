<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\MembershipType;
use App\Models\Role;
use App\Models\User;
use App\Services\LoginLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Block 1 staff tools (admin, librarian):
 * B2.3 approve/reject new registrations, B2.5 temporary password reset,
 * B2.1 import students/teachers from Excel.
 */
class MemberAccountController extends Controller
{
    /**
     * GET /member-accounts/pending: people who signed up themselves and still need the
     * one-time desk check before borrowing (and, if Settings asks for it, approval to enter).
     */
    public function pending(Request $request)
    {
        // Ready first: deposit already paid (KHQR), then those who sent an ID photo, then oldest.
        $members = Member::with('user')
            ->where(fn ($q) => $q
                ->whereHas('user', fn ($u) => $u->where('status', 'pending'))
                ->orWhere(fn ($r) => $r->where('source', 'register')->whereNull('borrow_verified_at')
                    ->whereHas('user', fn ($u) => $u->whereIn('status', ['active', 'pending']))))
            ->orderByRaw("CASE WHEN deposit_status = 'paid' THEN 0 ELSE 1 END")
            ->orderByRaw('CASE WHEN id_document IS NULL THEN 1 ELSE 0 END')
            ->oldest()
            ->paginate($request->input('per_page', 15));

        return response()->json($members);
    }

    /**
     * POST /member-accounts/{member}/approve (= "verify"): staff saw the ID card / letter at the
     * desk, chose the type, and (externals) took the deposit. From now on the member may borrow.
     */
    public function approve(Request $request, Member $member)
    {
        $data = $request->validate([
            // The desk must say it really looked at the document
            'id_checked'      => ['accepted'],
            // The number on the ID card / letter that was shown (proof for later)
            'identity_card_no' => ['nullable', 'string', 'max:30'],
            'membership_type' => ['required', 'string', Rule::exists('membership_types', 'code')->where('is_active', true)],
            'student_id'      => ['nullable', 'string', 'max:30', Rule::unique('members', 'student_id')->ignore($member->id)],
            'expiry_date'     => ['nullable', 'date', 'after:today'],
            // B6.2: staff took the deposit in cash while approving
            'deposit_paid_cash' => ['nullable', 'boolean'],
        ]);

        $needsCheck = $member->user?->status === 'pending'
            || ($member->source === 'register' && ! $member->borrow_verified_at);
        if (! $needsCheck) {
            return response()->json(['message' => __('account.NOT_PENDING')], 422);
        }

        $type = MembershipType::where('code', $data['membership_type'])->first();
        $staff = $request->user();

        DB::transaction(function () use ($member, $data, $type, $staff) {
            $member->update(array_filter([
                'membership_type'  => $type->code,
                'max_borrow_limit' => $type->max_books,
                'student_id'       => $data['student_id'] ?? null,
                'expiry_date'      => $data['expiry_date'] ?? null,
                'identity_card_no' => $data['identity_card_no'] ?? null,
                'status'           => 'active',
            ], fn ($v) => ! is_null($v)));

            $member->forceFill([
                'borrow_verified_at'  => now(),
                'borrow_verified_by'  => $staff->id,
                'borrow_verified_via' => 'staff',
            ])->save();

            // Seen in person with an ID: the e-mail no longer matters for the door
            $member->user->forceFill([
                'status'            => 'active',
                'email_verified_at' => $member->user->email_verified_at ?? now(),
            ])->save();
        });

        // Audit: who checked whom (shown in the login / activity logs)
        \App\Services\LoginLogger::record('staff_verify', $member->user, true,
            'by ' . $staff->name . ' <' . $staff->email . '> as ' . $type->code);

        // Said "external" at sign-up but staff found they are a student: no deposit owed.
        $member = $member->fresh();
        if ($member->deposit_status === 'unpaid' && (int) $type->deposit_amount === 0) {
            $member->update(['deposit_status' => 'none', 'deposit_amount' => 0]);
        }

        $this->forgetIdDocument($member);

        // B6.2: external (or any type with a deposit) must pay before borrowing.
        $deposits = app(\App\Services\DepositService::class);
        $member = $deposits->require($member->fresh());
        if ($request->boolean('deposit_paid_cash') && $member->deposit_status === 'unpaid') {
            $deposits->recordCash($member, $request->user());
        }

        return response()->json([
            'message' => __('account.APPROVED'),
            'member'  => $member->fresh()->load('user'),
        ]);
    }

    /** GET /member-accounts/{member}/id-document: the ID photo sent at sign-up (staff only). */
    public function idDocument(Member $member)
    {
        $path = $member->getRawOriginal('id_document');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The ID photo is only needed to decide; it is deleted once staff approve or reject. */
    private function forgetIdDocument(Member $member): void
    {
        $path = $member->getRawOriginal('id_document');
        if ($path) {
            Storage::disk('local')->delete($path);
            $member->forceFill(['id_document' => null])->saveQuietly();
        }
    }

    /** POST /member-accounts/{member}/reject: remove a registration that can't be verified. */
    public function reject(Request $request, Member $member)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        if ($member->user?->status !== 'pending') {
            return response()->json(['message' => __('account.NOT_PENDING')], 422);
        }

        $this->forgetIdDocument($member);

        DB::transaction(function () use ($member, $data) {
            $member->update(['remarks' => trim('Rejected: ' . ($data['reason'] ?? ''))]);
            $member->user->tokens()->delete();
            $member->delete();
            $member->user->delete();
        });

        return response()->json(['message' => __('account.REJECTED')]);
    }

    /**
     * POST /auth/users/{user}/reset-credentials (B2.5): make a temporary password,
     * clear the PIN, log out every device, and force a password change at next login.
     */
    public function resetCredentials(Request $request, User $user)
    {
        if ($request->user()->role?->name === 'librarian' && $user->role?->name !== 'member') {
            return response()->json(['message' => __('account.RESET_ONLY_MEMBERS')], 403);
        }

        $temporary = $this->temporaryPassword();
        $wasInactive = $user->status === 'inactive';

        $user->forceFill([
            'password'             => Hash::make($temporary),
            'must_change_password' => true,
            'pin'                  => null,
            'pin_failed_attempts'  => 0,
            'pin_locked_until'     => null,
            // A staff-reset imported account becomes usable straight away.
            'status'               => $user->status === 'inactive' ? 'active' : $user->status,
        ])->save();

        $user->tokens()->delete();

        // Audit: which staff member activated / reset this account (shown in Login history)
        $staff = $request->user();
        LoginLogger::record(
            $wasInactive ? 'staff_activate' : 'staff_reset',
            $user,
            true,
            null,
            'by ' . $staff->name . ' <' . $staff->email . '>',
        );

        return response()->json([
            'message'            => __('account.CREDENTIALS_RESET'),
            'temporary_password' => $temporary, // shown once, never stored in plain text
            'login'              => $user->member?->student_id ?? $user->email,
        ]);
    }

    /**
     * POST /member-accounts/{member}/school-card {on} - 05/12: the desk switches the school card
     * on at once (new card, or after the school updated it). Off = the card stops at the door,
     * the phone QR keeps working.
     */
    public function schoolCard(Request $request, Member $member)
    {
        $data = $request->validate(['on' => ['required', 'boolean']]);
        $member->update(['has_school_card' => $data['on']]);
        LoginLogger::record($data['on'] ? 'school_card_on' : 'school_card_off', $member->user, true, null, $member->student_id);

        return response()->json([
            'message'         => __($data['on'] ? 'account.SCHOOL_CARD_ON' : 'account.SCHOOL_CARD_OFF'),
            'has_school_card' => (bool) $member->has_school_card,
        ]);
    }

    /**
     * POST /member-accounts/import (B2.1): Excel/CSV with columns
     * student_id, name, class_name, date_of_birth, membership_type, phone, email.
     * dry_run=1 only checks the rows and returns errors, so staff can fix the file first.
     */
    public function import(Request $request)
    {
        $request->validate([
            'file'    => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
            'dry_run' => ['nullable', 'boolean'],
            // 05/12: new school year — rows whose student_id exists update that member
            // (class, type, school card, expiry…); the same card keeps working.
            'update_existing' => ['nullable', 'boolean'],
        ]);
        $updateMode = $request->boolean('update_existing');

        // Changing hundreds of existing members at once (and renewing them) is the admin's job;
        // a librarian may still add new members from a file.
        if ($updateMode && $request->user()->role?->name !== 'admin') {
            return response()->json(['code' => 'IMPORT_UPDATE_ADMIN', 'message' => __('account.IMPORT_UPDATE_ADMIN')], 403);
        }

        $sheet = Excel::toArray(new class implements ToArray, WithHeadingRow {
            public function array(array $array): void
            {
            }
        }, $request->file('file'))[0] ?? [];

        // A remote database (Neon) costs a round trip per query, so look up
        // existing IDs and emails once for the whole file, not once per row.
        @set_time_limit(300);

        $types = MembershipType::where('is_active', true)->pluck('max_books', 'code');
        $normalized = array_map(fn ($raw) => $this->normalizeRow($raw), $sheet);
        $fileIds = array_values(array_filter(array_map(fn ($r) => strtoupper($r['student_id']), $normalized)));
        $fileEmails = array_values(array_filter(array_map(fn ($r) => $r['email'], $normalized)));
        // student_id (upper) => member, email (lower) => user id
        $existing = $fileIds
            ? Member::withTrashed()->whereIn(DB::raw('UPPER(student_id)'), $fileIds)->get(['id', 'user_id', 'student_id', 'deleted_at'])
                ->keyBy(fn ($m) => strtoupper($m->student_id))->all()
            : [];
        $takenEmails = $fileEmails
            ? User::withTrashed()->whereIn(DB::raw('LOWER(email)'), $fileEmails)->get(['id', 'email'])
                ->mapWithKeys(fn ($u) => [strtolower($u->email) => $u->id])->all()
            : [];
        $seenIds = [];
        $rows = [];

        foreach ($normalized as $index => $row) {
            if ($row['student_id'] === '' && $row['name'] === '') {
                continue; // empty line
            }

            $errors = [];
            $match = $existing[strtoupper($row['student_id'])] ?? null;
            $action = $match ? 'update' : 'create';

            if ($row['student_id'] === '') {
                $errors[] = 'student_id is required';
            } elseif (isset($seenIds[$row['student_id']])) {
                $errors[] = 'student_id appears twice in the file';
            } elseif ($match && $match->deleted_at) {
                $errors[] = 'student_id belongs to a deleted member (restore it first)';
            } elseif ($match && ! $updateMode) {
                $errors[] = 'student_id already exists (tick "update existing" for a new school year)';
            }

            if ($row['name'] === '') {
                $errors[] = 'name is required';
            }

            if (! $row['date_of_birth']) {
                $errors[] = 'date_of_birth is missing or not a date';
            }

            if (! $types->has($row['membership_type'])) {
                $errors[] = "membership_type \"{$row['membership_type']}\" does not exist";
            }

            if ($row['email'] !== '') {
                if (! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'email is not valid';
                } elseif (isset($takenEmails[$row['email']]) && $takenEmails[$row['email']] !== $match?->user_id) {
                    $errors[] = 'email already exists';
                }
            }

            $seenIds[$row['student_id']] = true;
            $rows[] = ['line' => $index + 2, 'data' => $row, 'errors' => $errors, 'action' => $action, 'member_id' => $match?->id];
        }

        $invalid = array_values(array_filter($rows, fn ($r) => $r['errors']));

        $toUpdate = array_values(array_filter($rows, fn ($r) => $r['action'] === 'update'));
        $toCreate = array_values(array_filter($rows, fn ($r) => $r['action'] === 'create'));

        if ($request->boolean('dry_run') || $invalid) {
            return response()->json([
                'total'   => count($rows),
                'valid'   => count($rows) - count($invalid),
                'will_create' => count($toCreate),
                'will_update' => count($toUpdate),
                'invalid' => $invalid,
                'preview' => array_slice(array_map(fn ($r) => $r['data'], $rows), 0, 20),
                'imported'=> 0,
            ], $invalid && ! $request->boolean('dry_run') ? 422 : 200);
        }

        $memberRole = Role::firstOrCreate(['name' => 'member']);

        // Imported accounts cannot log in until the student activates (B2.2), so one
        // hash of a random secret serves every row; bcrypt per row would cost seconds.
        $lockedPassword = Hash::make(Str::random(40));
        $numbers = $this->generateMembershipNos(count($toCreate));

        DB::transaction(function () use ($toCreate, $toUpdate, $memberRole, $types, $lockedPassword, $numbers) {
            // New school year: same student, same card — only the data changes
            foreach ($toUpdate as $r) {
                $d = $r['data'];
                $member = Member::with('user')->find($r['member_id']);
                if (! $member) {
                    continue;
                }
                $member->update(array_filter([
                    'has_school_card'  => $d['has_school_card'],
                    'name_en'          => $d['name_en'] ?: null,
                    'gender'           => $d['gender'],
                    'date_of_birth'    => $d['date_of_birth'],
                    'class_name'       => $d['class_name'] ?: null,
                    'membership_type'  => $d['membership_type'],
                    'max_borrow_limit' => $types[$d['membership_type']],
                    'expiry_date'      => $d['expiry_date'],
                    // still on the school list = membership renewed (a suspension stays)
                    'status'           => $member->status === 'expired' ? 'active' : null,
                ], fn ($v) => $v !== null));
                $member->user?->update(array_filter([
                    'name'  => $d['name'],
                    'email' => $d['email'] ?: null,
                    'phone' => $d['phone'] ?: null,
                ]));
            }

            foreach ($toCreate as $i => $r) {
                $d = $r['data'];

                // Status "inactive": the student activates it with student ID + date of birth (B2.2).
                $user = User::create([
                    'name'     => $d['name'],
                    'email'    => $d['email'] ?: null,
                    'password' => $lockedPassword,
                    'phone'    => $d['phone'] ?: null,
                    'role_id'  => $memberRole->id,
                    'status'   => 'inactive',
                ]);

                Member::create([
                    'user_id'          => $user->id,
                    'membership_no'    => $numbers[$i],
                    'student_id'       => $d['student_id'],
                    'source'           => 'import',
                    'has_school_card'  => $d['has_school_card'],
                    'name_en'          => $d['name_en'] ?: null,
                    'gender'           => $d['gender'],
                    'date_of_birth'    => $d['date_of_birth'],
                    'class_name'       => $d['class_name'] ?: null,
                    'membership_type'  => $d['membership_type'],
                    'max_borrow_limit' => $types[$d['membership_type']],
                    'join_date'        => now(),
                    'expiry_date'      => $d['expiry_date'],
                    'status'           => 'active',
                ]);
            }
        });

        // Who imported what, and when (Login history + every admin is told)
        $file = mb_substr((string) $request->file('file')->getClientOriginalName(), 0, 120);
        LoginLogger::record('members_import', $request->user(), true, $updateMode ? 'update' : 'create',
            $file . ' · +' . count($toCreate) . ' / ~' . count($toUpdate));
        \App\Services\StaffAlert::send(
            __('account.IMPORT_ALERT_TITLE'),
            __('account.IMPORT_ALERT_BODY', ['who' => $request->user()->name, 'file' => $file, 'created' => count($toCreate), 'updated' => count($toUpdate)]),
            '/members',
            'staff',
            $request->user()->id,
            ['admin'],
        );

        return response()->json([
            'message'  => __('account.IMPORT_DONE_UPDATE', ['created' => count($toCreate), 'updated' => count($toUpdate)]),
            'total'    => count($rows),
            'valid'    => count($rows),
            'invalid'  => [],
            'imported' => count($rows),
            'created'  => count($toCreate),
            'updated'  => count($toUpdate),
        ], 201);
    }

    /** Clean one sheet row: trim text, lower-case email/type, read Excel or text dates. */
    private function normalizeRow(array $raw): array
    {
        $get = fn (string $key) => trim((string) ($raw[$key] ?? ''));

        return [
            'student_id'      => $get('student_id'),
            'name'            => $get('name'),
            'name_en'         => $get('name_en'),
            'gender'          => $this->parseGender($get('gender')),
            // A university list = enrolled students, who hold its card. Empty means yes;
            // write "no" for students still waiting for their card (they get a library card).
            'has_school_card' => $this->parseYesNo($get('school_card'), true),
            'class_name'      => $get('class_name'),
            'date_of_birth'   => $this->parseDate($raw['date_of_birth'] ?? null),
            'membership_type' => strtolower($get('membership_type')) ?: 'student',
            'phone'           => $get('phone'),
            'email'           => strtolower($get('email')),
            // optional: end of this school year (cards stop working after it)
            'expiry_date'     => $this->parseDate($raw['expiry_date'] ?? null),
        ];
    }

    /** ប្រុស/ស្រី, M/F, male/female, boy/girl -> male | female | null */
    /** yes/no in English or Khmer; an empty cell gives $default. */
    private function parseYesNo(string $value, bool $default): bool
    {
        $v = mb_strtolower(trim($value));
        if ($v === '') {
            return $default;
        }
        if (in_array($v, ['no', 'n', 'false', '0', 'គ្មាន', 'អត់', 'អត់មាន', 'មិនមាន', 'ទេ'], true)) {
            return false;
        }

        return true; // yes, y, 1, មាន, or a card number
    }

    private function parseGender(string $value): ?string
    {
        $v = mb_strtolower(trim($value));

        return match (true) {
            in_array($v, ['ប្រុស', 'm', 'male', 'boy', 'b'], true)    => 'male',
            in_array($v, ['ស្រី', 'f', 'female', 'girl', 'g'], true) => 'female',
            default                                                   => null,
        };
    }

    private function parseDate($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->toDateString();
            }

            foreach (['d/m/Y', 'Y-m-d', 'd-m-Y', 'm/d/Y'] as $format) {
                $date = Carbon::createFromFormat('!' . $format, trim($value));
                if ($date && $date->format($format) === trim($value)) {
                    return $date->toDateString();
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /** 10 characters, no look-alike letters, so it is easy to read out at the desk. */
    private function temporaryPassword(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    /** $count unique membership numbers, checked against the database in one query. */
    private function generateMembershipNos(int $count): array
    {
        $numbers = [];
        while (count($numbers) < $count) {
            $batch = [];
            while (count($batch) + count($numbers) < $count) {
                $no = 'MEM-' . date('Y') . '-' . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);
                if (! isset($numbers[$no])) {
                    $batch[$no] = true;
                }
            }
            $taken = Member::withTrashed()->whereIn('membership_no', array_keys($batch))->pluck('membership_no')->flip();
            foreach (array_keys($batch) as $no) {
                if (! isset($taken[$no])) {
                    $numbers[$no] = true;
                }
            }
        }

        return array_keys($numbers);
    }

    private function generateMembershipNo(): string
    {
        do {
            $no = 'MEM-' . date('Y') . '-' . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        } while (Member::withTrashed()->where('membership_no', $no)->exists());

        return $no;
    }
}
