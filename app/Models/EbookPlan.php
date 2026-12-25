<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** B8.3: a length of e-book pass (1, 3, 6, 12 months) with its prices in whole Riel. */
class EbookPlan extends Model
{
    protected $fillable = ['months', 'price_public_khr', 'price_school_khr', 'is_active'];

    protected $casts = [
        'months'           => 'integer',
        'price_public_khr' => 'integer',
        'price_school_khr' => 'integer',
        'is_active'        => 'boolean',
    ];

    public function passes()
    {
        return $this->hasMany(EbookPass::class, 'plan_id');
    }
}
