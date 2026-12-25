<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * B8.3: one e-book pass purchase. "pending" until the bank confirms the KHQR payment,
 * then "active" from starts_at to ends_at. A pass bought early starts when the
 * previous one ends, so starts_at can be in the future.
 */
class EbookPass extends Model
{
    public const PENDING = 'pending';
    public const ACTIVE = 'active';

    protected $fillable = ['user_id', 'plan_id', 'months', 'amount_khr', 'status', 'starts_at', 'ends_at'];

    protected $casts = [
        'months'     => 'integer',
        'amount_khr' => 'integer',
        'starts_at'  => 'datetime',
        'ends_at'    => 'datetime',
    ];

    /** Paid and open right now. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now());
    }

    /** Paid and not finished yet: open now, or bought early and starting later. */
    public function scopeNotEnded(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE)->where('ends_at', '>', now());
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function plan()
    {
        return $this->belongsTo(EbookPlan::class, 'plan_id');
    }

    public function payments()
    {
        return $this->morphMany(Payment::class, 'payable');
    }
}
