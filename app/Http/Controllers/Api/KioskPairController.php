<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KioskDevice;
use App\Models\User;
use App\Services\LoginLogger;
use App\Support\VisitSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * The two ways in are kept apart:
 *  - People (admin, librarian, member) use /auth/login.
 *  - A kiosk tablet never has a password: it joins with a one-time code (POST /kiosk/pair)
 *    and only staff can take it off the door (POST /kiosk/sign-out).
 */
class KioskPairController extends Controller
{
    public const CODE_MINUTES = 10;

    public static function hashCode(string $code): string
    {
        return hash('sha256', $code);
    }

    /** POST /kiosk/pair (public, throttled): code from Settings → Kiosk → "Pair tablet". */
    public function pair(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);

        $device = KioskDevice::with('user')
            ->where('pair_code_hash', self::hashCode($data['code']))
            ->where('pair_code_expires_at', '>', now())
            ->first();

        if (! $device || ! $device->user) {
            LoginLogger::record('kiosk_pair_failed', null, false, 'KIOSK_CODE_INVALID', 'code');

            return response()->json([
                'code'    => 'KIOSK_CODE_INVALID',
                'message' => __('account.KIOSK_CODE_INVALID'),
            ], 422);
        }

        $user = $device->user;

        // One tablet per kiosk: the old tablet (if any) is signed out.
        $user->tokens()->delete();
        $device->forceFill(['pair_code_hash' => null, 'pair_code_expires_at' => null])->save();

        $expiresAt = now()->addDays(VisitSettings::kioskDays());
        LoginLogger::record('kiosk_paired', $user, true, null, $device->name, $device->name);

        return response()->json([
            'message'        => __('account.KIOSK_PAIRED', ['name' => $device->name]),
            // role must be loaded: the app routes the tablet by user.role.name ("kiosk")
            'user'           => $user->load('role'),
            'account_notice' => null,
            'token_type'     => 'Bearer',
            'access_token'   => $user->createToken('kiosk_tablet', ['*'], $expiresAt)->plainTextToken,
            'expires_at'     => $expiresAt,
        ]);
    }

    /** POST /kiosk/sign-out (kiosk token): a librarian or admin must type their own login. */
    public function signOut(Request $request)
    {
        $data = $request->validate([
            'login'    => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:128'],
        ]);

        $staff = User::with('role')->where('email', mb_strtolower(trim($data['login'])))->first();
        $ok = $staff
            && in_array($staff->role?->name, ['admin', 'librarian'], true)
            && $staff->status === 'active'
            && Hash::check($data['password'], $staff->password);

        $kiosk = $request->user();
        $deviceName = KioskDevice::where('user_id', $kiosk->id)->value('name');

        if (! $ok) {
            LoginLogger::record('kiosk_signed_out', $staff, false, 'KIOSK_STAFF_ONLY', $data['login'], $deviceName);

            return response()->json([
                'code'    => 'KIOSK_STAFF_ONLY',
                'message' => __('account.KIOSK_STAFF_ONLY'),
            ], 422);
        }

        $kiosk->currentAccessToken()?->delete();
        LoginLogger::record('kiosk_signed_out', $staff, true, null, $data['login'], $deviceName);

        return response()->json(['message' => __('account.KIOSK_SIGNED_OUT')]);
    }
}
