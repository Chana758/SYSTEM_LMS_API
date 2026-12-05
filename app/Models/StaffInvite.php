<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One-time invite link for a new librarian (05/12). */
class StaffInvite extends Model
{
    protected $fillable = ['token_hash', 'name', 'position', 'role', 'created_by', 'expires_at', 'used_at', 'used_by'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at'    => 'datetime',
    ];

    protected $appends = ['state'];

    /** pending | used | expired */
    public function getStateAttribute(): string
    {
        if ($this->used_at) {
            return 'used';
        }

        return $this->expires_at && $this->expires_at->isPast() ? 'expired' : 'pending';
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'used_by');
    }

    public static function findByToken(string $token): ?self
    {
        return static::where('token_hash', hash('sha256', $token))->first();
    }
}
