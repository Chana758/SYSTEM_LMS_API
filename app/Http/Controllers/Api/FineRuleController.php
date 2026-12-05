<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\FineRules;
use Illuminate\Http\Request;

/** 05/12: Settings → Fine rules. Staff read them (to fill amounts); only the admin changes them. */
class FineRuleController extends Controller
{
    public function index()
    {
        return response()->json(FineRules::all());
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
        ]);

        return response()->json(['message' => __('payments.RULES_SAVED'), 'rules' => FineRules::save($data)]);
    }
}
