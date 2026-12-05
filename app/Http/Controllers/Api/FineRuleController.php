<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MembershipType;
use App\Support\FineRules;
use Illuminate\Http\Request;

/** 05/12: Settings → Fine rules. Staff read them (to fill amounts); only the admin changes them. */
class FineRuleController extends Controller
{
    public function index()
    {
        return response()->json(FineRules::all() + ['overdue' => $this->overdue()]);
    }

    /** Overdue fine per day lives on each membership type; shown and changed here too. */
    private function overdue(): array
    {
        return MembershipType::orderBy('id')->get(['code', 'label', 'fine_per_day', 'is_active'])
            ->map(fn ($t) => ['code' => $t->code, 'label' => $t->label, 'fine_per_day' => (int) $t->fine_per_day, 'is_active' => (bool) $t->is_active])
            ->all();
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'damaged'          => ['required', 'integer', 'min:100', 'max:2000000'],
            'lost_default'     => ['required', 'integer', 'min:100', 'max:2000000'],
            'lost_use_price'   => ['required', 'boolean'],
            'lost_fee'         => ['nullable', 'integer', 'min:0', 'max:2000000'],
            'others'           => ['nullable', 'array', 'max:30'],
            'others.*.label'   => ['required', 'string', 'max:120'],
            'others.*.amount'  => ['required', 'integer', 'min:100', 'max:2000000'],
            'overdue'                => ['nullable', 'array'],
            'overdue.*.code'         => ['required', 'string', 'exists:membership_types,code'],
            'overdue.*.fine_per_day' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        foreach ($data['overdue'] ?? [] as $row) {
            MembershipType::where('code', $row['code'])->update(['fine_per_day' => $row['fine_per_day']]);
        }
        unset($data['overdue']);

        // New rate shows at once on books still out late (not only after the nightly run)
        // (all types: a rate saved earlier is also applied now)
        $recalculated = app(\App\Services\OverdueFineService::class)->recalcOpen();

        return response()->json([
            'message' => $recalculated ? __('payments.RULES_SAVED_RECALC', ['n' => $recalculated]) : __('payments.RULES_SAVED'),
            'rules'   => FineRules::save($data) + ['overdue' => $this->overdue()],
        ]);
    }
}
