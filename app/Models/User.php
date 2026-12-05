<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'phone', 'avatar',
        'language_preference', 'role_id', 'status',
        'qr_login_token', 'qr_login_token_expires_at',
    ];

    // must_change_password and pin are set with forceFill() only, never from request input.

    protected $hidden = [
        'password', 'remember_token', 'qr_login_token', 'pin', 'pin_failed_attempts',
        'telegram_chat_id', 'telegram_link_code', 'telegram_link_expires_at',
        'email_code', 'email_code_expires_at', 'email_code_attempts',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'qr_login_token_expires_at' => 'datetime',
        'is_demo' => 'boolean',
        'must_change_password' => 'boolean',
        'pin_locked_until' => 'datetime',
        'telegram_linked_at' => 'datetime',
        'telegram_link_expires_at' => 'datetime',
        'email_code_expires_at' => 'datetime',
        'email_code_attempts' => 'integer',
    ];

    // Always include has_qr_card in serialized output (the token itself stays hidden)
    protected $appends = ['has_qr_card', 'has_pin', 'has_telegram'];

    /** 05/12: every phone is saved in one form (+855 97… → 097…), whatever screen it came from. */
    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = \App\Support\Phone::normalize($value === null ? null : (string) $value);
    }

    public function getHasTelegramAttribute(): bool
    {
        return ! empty($this->attributes['telegram_chat_id'] ?? null);
    }

    /** True when the user has set a 4-digit PIN (used at self-checkout). */
    public function getHasPinAttribute(): bool
    {
        return ! is_null($this->pin);
    }

    /** True if the user has a QR login card that has not expired. */
    public function getHasQrCardAttribute(): bool
    {
        return ! is_null($this->qr_login_token)
            && $this->qr_login_token_expires_at
            && ! $this->qr_login_token_expires_at->isPast();
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function member()
    {
        return $this->hasOne(Member::class);
    }

    public function librarian()
    {
        return $this->hasOne(Librarian::class);
    }

    public function preference()
    {
        return $this->hasOne(UserPreference::class);
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }
}