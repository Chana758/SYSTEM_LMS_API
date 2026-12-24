<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BorrowTransaction extends Model
{
    use HasFactory;

    protected $table = 'borrow_transactions';

    protected $fillable = [
        'book_copy_id',
        'member_id',
        'librarian_id',
        'returned_by',
        'borrow_date',
        'due_date',
        'return_date',
        'status',
        'renewed_count',
        'notes',
    ];

    protected $casts = [
        'borrow_date'   => 'date:Y-m-d',
        'due_date'      => 'date:Y-m-d',
        'return_date'   => 'date:Y-m-d',
        'renewed_count' => 'integer',
    ];

    /** L2: lets the UI show "1 / 3" using the borrower's membership type (not a fixed 2). */
    protected $appends = ['max_renewals'];

    public function getMaxRenewalsAttribute(): int
    {
        static $byType = [];
        $code = $this->member?->membership_type;

        return $byType[$code] ??= (int) ($this->member?->loanRules()['max_renewals'] ?? MembershipType::defaults()['max_renewals']);
    }

    public function bookCopy(): BelongsTo
    {
        return $this->belongsTo(BookCopy::class, 'book_copy_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function librarian(): BelongsTo
    {
        return $this->belongsTo(Librarian::class, 'librarian_id');
    }

    /** CIR3: the librarian who took the book back. */
    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(Librarian::class, 'returned_by');
    }

    public function fines(): HasMany
    {
        return $this->hasMany(Fine::class, 'borrow_id');
    }

    /**
     * 05/12: a book still out is "borrowed" OR "overdue" (some jobs mark late loans "overdue").
     * Every count of loans still out must use this, not status = 'borrowed' alone.
     */
    public function scopeOut($query)
    {
        return $query->whereIn('status', ['borrowed', 'overdue']);
    }

    /** Still out and past the due date. */
    public function scopeLate($query)
    {
        return $query->whereIn('status', ['borrowed', 'overdue'])->whereDate('due_date', '<', now()->toDateString());
    }
}
