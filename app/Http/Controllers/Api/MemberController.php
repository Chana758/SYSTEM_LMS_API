<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Member\StoreMemberRequest;
use App\Http\Requests\Member\UpdateMemberRequest;
use App\Models\Member;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class MemberController extends Controller
{
    /** List members with search, status and membership type filters. */
    public function index(Request $request)
    {
        $query = Member::query()->with('user');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('membership_no', 'ilike', "%{$search}%")
                  ->orWhere('name_en', 'ilike', "%{$search}%")
                  ->orWhere('student_id', 'ilike', "%{$search}%")
                  ->orWhere('class_name', 'ilike', "%{$search}%")
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'ilike', "%{$search}%")
                         ->orWhere('email', 'ilike', "%{$search}%");
                  });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('source')) {
            $query->where('source', $request->input('source'));
        }

        // 05/12: self sign-ups waiting for the desk check / already allowed to borrow
        if ($request->input('borrow') === 'unverified') {
            $query->where('source', 'register')->whereNull('borrow_verified_at');
        } elseif ($request->input('borrow') === 'verified') {
            $query->where(fn ($q) => $q->where('source', '!=', 'register')->orWhereNotNull('borrow_verified_at'));
        }

        if ($request->filled('school_card')) {
            $query->where('has_school_card', $request->boolean('school_card'));
        }

        if ($request->filled('membership_type')) {
            $query->where('membership_type', $request->input('membership_type'));
        }

                $members = $query->latest()->paginate($request->input('per_page', 15));

        // Counts across ALL members (not just this page, and not affected by filters)
        $counts = Member::query()
            ->selectRaw("
                COUNT(*) AS total,
                COUNT(*) FILTER (WHERE status = 'active') AS active,
                COUNT(*) FILTER (WHERE status = 'inactive') AS inactive,
                COUNT(*) FILTER (WHERE status = 'expired') AS expired
            ")
            ->first();

        return response()->json(array_merge($members->toArray(), [
            'stats' => [
                'total'    => (int) $counts->total,
                'active'   => (int) $counts->active,
                'inactive' => (int) $counts->inactive,
                'expired'  => (int) $counts->expired,
            ],
        ]));
    }

    /** Create a member (user account + member profile). */
    public function store(StoreMemberRequest $request)
    {
        $validated = $request->validated();

        $memberRole = Role::firstOrCreate(['name' => 'member']);

        $member = DB::transaction(function () use ($validated, $memberRole) {
            $user = User::create([
                'name'     => $validated['name'],
                'email'    => $validated['email'],
                'password' => Hash::make($validated['password']),
                'phone'    => $validated['phone'] ?? null,
                'role_id'  => $memberRole->id,
                'status'   => 'active',
            ]);

            return Member::create([
                'user_id'           => $user->id,
                'membership_no'     => $this->generateMembershipNo(),
                'identity_card_no'  => $validated['identity_card_no'] ?? null,
                'emergency_contact' => $validated['emergency_contact'] ?? null,
                'name_en'           => $validated['name_en'] ?? null,
                'gender'            => $validated['gender'] ?? null,
                'student_id'        => $validated['student_id'] ?? null,
                'source'            => 'staff',
                'has_school_card'   => (bool) ($validated['has_school_card'] ?? false),
                'class_name'        => $validated['class_name'] ?? null,
                'date_of_birth'     => $validated['date_of_birth'] ?? null,
                'membership_type'   => $validated['membership_type'],
                // 05/12: the limit comes from the membership type (teacher 3, student 2, external 1)
                'max_borrow_limit'  => (int) (\App\Models\MembershipType::where('code', $validated['membership_type'])->value('max_books') ?? 2),
                'address'           => $validated['address'] ?? null,
                'join_date'         => now(),
                'expiry_date'       => $validated['expiry_date'] ?? null,
                'status'            => $validated['status'] ?? 'active',
            ]);
        });

        return response()->json([
            'message' => 'Member created successfully.',
            'member'  => $member->load('user'),
        ], 201);
    }

    /** Show one member with user and role. */
    public function show(Member $member)
    {
        return response()->json($member->load('user.role'));
    }

    /** Update a member, splitting fields between the user and member records. */
    public function update(UpdateMemberRequest $request, Member $member)
    {
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $member) {
            // Update User fields (name, email, phone)
            $userFields = array_intersect_key($validated, array_flip(['name', 'email', 'phone']));
            if (! empty($userFields)) {
                $member->user->update($userFields);
            }

            // Update Member fields
            $memberFields = array_diff_key($validated, array_flip(['name', 'email', 'phone']));
            // The loan limit always follows the membership type
            unset($memberFields['max_borrow_limit']);
            $type = $memberFields['membership_type'] ?? $member->membership_type;
            $memberFields['max_borrow_limit'] = (int) (\App\Models\MembershipType::where('code', $type)->value('max_books') ?? $member->max_borrow_limit);
            if (! empty($memberFields)) {
                $member->update($memberFields);
            }
        });

        return response()->json([
            'message' => 'Member updated successfully.',
            'member'  => $member->fresh()->load('user'),
        ]);
    }

    /** Soft delete a member. */
    public function destroy(Member $member)
    {
        // Books out or money owed: settle first, otherwise the history would point at nobody
        $out = \App\Models\BorrowTransaction::where('member_id', $member->id)->whereIn('status', ['borrowed', 'overdue'])->count();
        $owed = \App\Models\Fine::where('status', 'unpaid')->whereHas('borrow', fn ($q) => $q->where('member_id', $member->id))->count();
        if ($out || $owed) {
            return response()->json([
                'message' => __('account.DELETE_BLOCKED', ['books' => $out, 'fines' => $owed]),
            ], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($member) {
            $user = $member->user;
            if ($user) {
                // Close the login too, and free the e-mail / phone so the person can sign up again correctly
                $user->tokens()->delete();
                $member->forceFill(['remarks' => trim(($member->remarks ? $member->remarks . ' | ' : '') . 'deleted phone: ' . ($user->phone ?? '—'))])->save();
                $user->forceFill([
                    'email'          => $user->email ? 'deleted.' . $user->id . '.' . $user->email : null,
                    'phone'          => null,
                    'qr_login_token' => null,
                ])->save();
                $user->delete();
            }
            $member->delete();
        });

        return response()->json(['message' => 'Member deleted successfully.']);
    }

    /** Restore a soft-deleted member. */
    public function restore($id)
    {
        $member = Member::withTrashed()->findOrFail($id);
        $member->restore();

        // Undo what destroy() did to the account (if the e-mail was not taken again meanwhile)
        $user = \App\Models\User::withTrashed()->find($member->user_id);
        if ($user) {
            $user->restore();
            if ($user->email && preg_match('/^deleted\.' . $user->id . '\.(.+)$/', $user->email, $m)
                && ! \App\Models\User::where('email', $m[1])->exists()) {
                $user->forceFill(['email' => $m[1]])->save();
            }
        }

        return response()->json([
            'message' => 'Member restored successfully.',
            'member'  => $member->load('user'),
        ]);
    }

    /** Show the logged-in member's own profile (read-only; only staff can edit it). */
    public function myProfile(Request $request)
    {
        $member = Member::where('user_id', $request->user()->id)
            ->with('user:id,name,email,phone,avatar')
            ->first();

        if (! $member) {
            return response()->json([
                'message' => 'No member profile is linked to this account.',
            ], 404);
        }

        return response()->json($member);
    }

    /** Generate a unique membership number like MEM-2026-000123 (includes soft-deleted records). */
    private function generateMembershipNo(): string
    {
        do {
            $no = 'MEM-' . date('Y') . '-' . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        } while (Member::withTrashed()->where('membership_no', $no)->exists());

        return $no;
    }
}