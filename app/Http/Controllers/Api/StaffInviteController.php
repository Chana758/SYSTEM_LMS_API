<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Librarian;
use App\Models\Role;
use App\Models\StaffInvite;
use App\Models\User;
use App\Services\LoginLogger;
use App\Support\AuthSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * 05/12: the admin invites a librarian with a one-time link (48 h). The librarian opens it and sets
 * their own e-mail and password, so nobody else ever knows the password and no e-mail is needed.
 */
class StaffInviteController extends Controller
{
    private const HOURS = 48;

    /** GET /staff-invites (admin) */
    public function index()
    {
        return response()->json(
            StaffInvite::with('creator:id,name', 'user:id,name,email')->latest()->limit(50)->get()
        );
    }

    /** POST /staff-invites (admin) {name, position?} → the link is shown once */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name'     => ['required', 'string', 'max:100'],
            'position' => ['nullable', 'string', 'max:100'],
        ]);

        $token = Str::random(48);
        $invite = StaffInvite::create([
            'token_hash' => hash('sha256', $token),
            'name'       => $data['name'],
            'position'   => $data['position'] ?? null,
            'role'       => 'librarian',
            'created_by' => $request->user()->id,
            'expires_at' => now()->addHours(self::HOURS),
        ]);

        return response()->json([
            'message' => __('account.INVITE_CREATED'),
            'invite'  => $invite,
            'path'    => '/staff-invite/' . $token, // the front end adds its own address
            'hours'   => self::HOURS,
        ], 201);
    }

    /** DELETE /staff-invites/{invite} (admin): cancel a link that was not used */
    public function destroy(StaffInvite $invite)
    {
        if ($invite->used_at) {
            return response()->json(['message' => __('account.INVITE_USED')], 422);
        }
        $invite->delete();

        return response()->json(['message' => __('account.INVITE_CANCELLED')]);
    }

    /** GET /staff-invites/{token}/check (public) */
    public function check(string $token)
    {
        $invite = StaffInvite::findByToken($token);
        if (! $invite || $invite->state !== 'pending') {
            return response()->json([
                'code'    => $invite?->state === 'used' ? 'INVITE_USED' : 'INVITE_INVALID',
                'message' => __($invite?->state === 'used' ? 'account.INVITE_USED' : 'account.INVITE_INVALID'),
            ], 404);
        }

        return response()->json([
            'name'       => $invite->name,
            'position'   => $invite->position,
            'expires_at' => $invite->expires_at,
        ]);
    }

    /** POST /staff-invites/{token}/accept (public) {name, email, phone?, password, password_confirmation} */
    public function accept(Request $request, string $token)
    {
        $invite = StaffInvite::findByToken($token);
        if (! $invite || $invite->state !== 'pending') {
            return response()->json(['code' => 'INVITE_INVALID', 'message' => __('account.INVITE_INVALID')], 404);
        }

        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name'     => ['required', 'string', 'max:100'],
            'email'    => ['required', 'string', 'email:rfc,strict', 'max:255', 'unique:users,email'],
            'phone'    => ['nullable', 'string', 'max:20', 'unique:users,phone'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($invite, $data) {
            // Lock the invite so the same link can never make two accounts
            $invite = StaffInvite::whereKey($invite->id)->lockForUpdate()->first();
            abort_if($invite->used_at, 404);

            $user = User::create([
                'name'     => $data['name'],
                'email'    => $data['email'],
                'password' => Hash::make($data['password']),
                'phone'    => $data['phone'] ?? null,
                'role_id'  => Role::firstOrCreate(['name' => $invite->role])->id,
                'status'   => 'active',
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            Librarian::create([
                'user_id'      => $user->id,
                'employee_id'  => $this->employeeId(),
                'position'     => $invite->position,
                'phone_number' => $data['phone'] ?? null,
                'hire_date'    => now(),
                'status'       => 'active',
            ]);

            $invite->update(['used_at' => now(), 'used_by' => $user->id]);

            return $user;
        });

        LoginLogger::record('staff_invite_accepted', $user, true, 'invite #' . $invite->id);

        $user->load('role', 'librarian');
        $expires = now()->addHours(AuthSettings::sessionStaffHours());

        return response()->json([
            'message'      => __('account.INVITE_ACCEPTED'),
            'user'         => $user,
            'token_type'   => 'Bearer',
            'access_token' => $user->createToken('auth_token', ['*'], $expires)->plainTextToken,
            'expires_at'   => $expires,
        ], 201);
    }

    private function employeeId(): string
    {
        do {
            $no = 'EMP-' . date('Y') . '-' . str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        } while (Librarian::withTrashed()->where('employee_id', $no)->exists());

        return $no;
    }
}
