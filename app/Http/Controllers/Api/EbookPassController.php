<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EbookPass;
use App\Models\EbookPlan;
use App\Models\Setting;
use App\Services\EbookAccess;
use App\Services\Payments\PaymentService;
use Illuminate\Http\Request;

/**
 * B8.3: e-book pass. One pass opens every paid e-book.
 * Members: plans with their own price, their pass, buy by KHQR.
 * Admin: plan prices and the "school members read free" setting.
 */
class EbookPassController extends Controller
{
    public function __construct(private EbookAccess $access)
    {
    }

    /** GET /ebook-plans - staff see every plan and both prices; others see active plans at their price. */
    public function plans(Request $request)
    {
        $user = $request->user();

        if ($this->access->isStaff($user)) {
            return response()->json([
                'plans'             => EbookPlan::orderBy('months')->get(),
                'ebook_school_free' => $this->access->schoolFree(),
                'free_for_me'       => true,
                'free_reason'       => 'staff',
            ]);
        }

        $freeForMe = $this->access->readsPaidFree($user);
        $verified = $this->access->isVerifiedSchool($user);

        $plans = EbookPlan::where('is_active', true)->orderBy('months')->get()
            ->map(fn (EbookPlan $plan) => [
                'id'        => $plan->id,
                'months'    => $plan->months,
                'price_khr' => $verified ? $plan->price_school_khr : $plan->price_public_khr,
                'tier'      => $verified ? 'school' : 'public',
            ]);

        return response()->json([
            'plans'       => $freeForMe ? [] : $plans,
            'free_for_me' => $freeForMe,
            'free_reason' => $freeForMe ? 'school' : null,
        ]);
    }

    /** GET /my-ebook-pass - the pass open now, any bought early, and the last day covered. */
    public function mine(Request $request)
    {
        $user = $request->user();

        $passes = EbookPass::where('user_id', $user->id)->notEnded()->orderBy('starts_at')
            ->get(['id', 'months', 'amount_khr', 'starts_at', 'ends_at']);

        return response()->json([
            'free_for_me' => $this->access->readsPaidFree($user),
            'current'     => $passes->first(fn ($p) => $p->starts_at->lte(now())),
            'upcoming'    => $passes->filter(fn ($p) => $p->starts_at->gt(now()))->values(),
            'paid_until'  => $passes->max('ends_at'),
        ]);
    }

    /**
     * POST /ebook-plans/{plan}/khqr - buy a pass. Only "currency" is read from the request:
     * the price comes from the plan in the database.
     */
    public function buy(Request $request, EbookPlan $plan, PaymentService $payments, PaymentController $presenter)
    {
        $result = $payments->startForEbookPass($request->user(), $plan, $presenter->currency($request));

        return response()->json($presenter->presentPayment($result['payment'], $result['qr_image'], $result['deeplink']) + [
            'pass' => $result['pass']->only('id', 'months', 'amount_khr', 'status'),
        ], 201);
    }

    /** PUT /ebook-plans/{plan} (admin) - whole Riel, at least 100 (the KHQR minimum). */
    public function updatePlan(Request $request, EbookPlan $plan)
    {
        $data = $request->validate([
            'price_public_khr' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
            'price_school_khr' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
            'is_active'        => ['sometimes', 'boolean'],
        ]);

        $plan->update($data);

        return response()->json(['message' => __('ebook_pass.PLAN_SAVED'), 'data' => $plan->fresh()]);
    }

    /** GET /ebook-settings (admin) */
    public function settings()
    {
        return response()->json(['ebook_school_free' => $this->access->schoolFree()]);
    }

    /** PUT /ebook-settings (admin) - off: verified students/teachers pay the school price. */
    public function updateSettings(Request $request)
    {
        $data = $request->validate(['ebook_school_free' => ['required', 'boolean']]);

        Setting::set('ebook_school_free', (bool) $data['ebook_school_free'], 'boolean', 'ebook_settings');

        return response()->json([
            'message'           => __('ebook_pass.SETTINGS_SAVED'),
            'ebook_school_free' => $this->access->schoolFree(),
        ]);
    }
}
