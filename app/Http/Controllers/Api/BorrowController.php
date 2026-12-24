<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Circulation\StoreBorrowRequest;
use App\Models\BookCopy;
use App\Models\BorrowTransaction;
use App\Models\Fine;
use App\Models\Librarian;
use App\Models\Member;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\UserPreference;
use App\Services\LoanPolicy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BorrowController extends Controller
{
    public function index(Request $request)
    {
        $query = BorrowTransaction::with(['member.user', 'bookCopy.book.category', 'librarian.user', 'returnedBy.user', 'fines'])
            ->latest();

        if ($request->status === 'overdue') {
            // still out and past the due date (the old Overdue page is now this filter)
            $query->late();
        } elseif ($request->status === 'borrowed') {
            $query->out(); // still out, late or not
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('member.user', fn ($qq) => $qq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('bookCopy.book', fn ($qq) => $qq->where('title', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('from')) {
            $query->whereDate('borrow_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->whereDate('borrow_date', '<=', $request->to);
        }

        return response()->json($query->paginate($request->get('per_page', 15)));
    }

    public function myBorrows(Request $request)
    {
        $member = Member::where('user_id', $request->user()->id)->firstOrFail();

        $borrows = BorrowTransaction::with(['member', 'bookCopy.book.category', 'fines'])
            ->where('member_id', $member->id)
            ->latest()
            ->paginate($request->get('per_page', 15));

        return response()->json($borrows);
    }

    public function store(StoreBorrowRequest $request, LoanPolicy $policy)
    {
        return DB::transaction(function () use ($request, $policy) {
            $member = Member::lockForUpdate()->findOrFail($request->member_id);

            // L1/A6: account, unpaid fines, max books (locked so two scans can't pass together)
            if ($refusal = $policy->refusal($member)) {
                return response()->json($refusal, 422);
            }

            $alreadyBorrowed = BorrowTransaction::where('member_id', $member->id)
                ->whereHas('bookCopy', fn ($q) => $q->where('book_id', $request->book_id))
                ->out()
                ->exists();

            if ($alreadyBorrowed) {
                return response()->json(['message' => __('loan.ALREADY_BORROWED')], 422);
            }

            // B4.3: the copy that was scanned, when given; otherwise any copy on the shelf
            $bookCopy = BookCopy::where('book_id', $request->book_id)
                ->when($request->filled('book_copy_id'), fn ($q) => $q->whereKey($request->book_copy_id))
                ->where('status', 'available')
                ->lockForUpdate()
                ->first();

            if (! $bookCopy && $request->filled('book_copy_id')) {
                return response()->json(['code' => 'COPY_NOT_AVAILABLE', 'message' => __('loan.COPY_NOT_AVAILABLE')], 422);
            }

            if (!$bookCopy) {
                return response()->json(['message' => __('loan.OUT_OF_STOCK')], 422);
            }

            $ownReservation = Reservation::where('book_id', $request->book_id)
                ->where('member_id', $member->id)
                ->where('status', 'ready')
                ->first();

            $blockedByOther = Reservation::where('book_id', $request->book_id)
                ->where('status', 'ready')
                ->where('member_id', '!=', $member->id)
                ->exists();

            if ($blockedByOther && !$ownReservation) {
                return response()->json(['message' => __('loan.RESERVED_FOR_OTHER')], 422);
            }

            $librarian = Librarian::where('user_id', $request->user()->id)->first();

            $borrow = BorrowTransaction::create([
                'member_id'     => $member->id,
                'book_copy_id'  => $bookCopy->id,
                'librarian_id'  => $librarian?->id,
                'borrow_date'   => now(),
                'due_date'      => now()->addDays((int) $member->loanRules()['loan_days']),
                'status'        => 'borrowed',
                'renewed_count' => 0,
            ]);

            $bookCopy->update(['status' => 'borrowed']);
            $bookCopy->book()->decrement('available_qty');

            if ($ownReservation) {
                $ownReservation->update(['status' => 'fulfilled']);
            }

            // CIR2: tell the member in their own language (not the librarian's)
            $locale = $this->memberLocale($member->user_id);
            Notification::create([
                'user_id' => $member->user_id,
                'title'   => __('loan.NOTIFY_BORROWED_TITLE', [], $locale),
                'message' => __('loan.NOTIFY_BORROWED_MESSAGE', [
                    'title' => $bookCopy->book->title,
                    'date'  => Carbon::parse($borrow->due_date)->format('d/m/Y'),
                ], $locale),
                'type'    => 'system',
                'link'    => "/my-borrows/{$borrow->id}",
                'is_read' => false,
                'sent_at' => now(),
            ]);

            return response()->json([
                'message' => __('loan.BORROWED'),
                'data'    => $borrow->load(['member.user', 'bookCopy.book.category']),
            ], 201);
        });
    }

    public function show(BorrowTransaction $borrow)
    {
        return response()->json($borrow->load(['member.user', 'bookCopy.book.category', 'librarian.user', 'returnedBy.user', 'fines']));
    }

    public function renew(Request $request, BorrowTransaction $borrow)
    {
        $user = $request->user();

        if ($user->role?->name === 'member') {
            $member = Member::where('user_id', $user->id)->firstOrFail();
            if ($borrow->member_id !== $member->id) {
                return response()->json(['message' => __('loan.RENEW_NOT_YOURS')], 403);
            }
        }

        if ($borrow->status !== 'borrowed') {
            return response()->json(['message' => __('loan.RENEW_NOT_ACTIVE')], 422);
        }

        if (Carbon::parse($borrow->due_date)->isPast()) {
            return response()->json(['message' => __('loan.RENEW_OVERDUE')], 422);
        }

        // A5: renewal limits come from the borrower's membership type
        $rules = $borrow->member->loanRules();
        $maxRenewals = (int) $rules['max_renewals'];

        if ($borrow->renewed_count >= $maxRenewals) {
            return response()->json(['message' => __('loan.RENEW_MAX', ['max' => $maxRenewals])], 422);
        }

        $hasQueuedReservation = Reservation::where('book_id', $borrow->bookCopy->book_id)
            ->whereIn('status', ['pending', 'ready'])
            ->exists();

        if ($hasQueuedReservation) {
            return response()->json(['message' => __('loan.RENEW_RESERVED')], 422);
        }

        $borrow->update([
            'due_date'      => Carbon::parse($borrow->due_date)->addDays((int) $rules['renew_days']),
            'renewed_count' => $borrow->renewed_count + 1,
        ]);

        return response()->json([
            'message' => __('loan.RENEWED'),
            'data'    => $borrow->fresh()->load(['member.user', 'bookCopy.book.category']),
        ]);
    }

    public function returnBook(Request $request, BorrowTransaction $borrow)
    {
        return DB::transaction(function () use ($request, $borrow) {
            // Lock the loan and check again inside the transaction: two clicks (or two librarians)
            // must not both return it, add the copy back twice or charge the damage/lost fine twice.
            $borrow = BorrowTransaction::lockForUpdate()->findOrFail($borrow->id);

            if ($borrow->status === 'returned') {
                return response()->json(['message' => __('loan.ALREADY_RETURNED')], 422);
            }

            // Whole calendar days late. Compare dates (startOfDay) and cast to int:
            // Carbon 3 (Laravel 12+) returns a float here, e.g. 2.37 days -> wrong fine amount.
            $daysLate = max(0, (int) Carbon::parse($borrow->due_date)->startOfDay()->diffInDays(now()->startOfDay(), false));
            $condition = $request->input('condition', 'good');

            $borrow->update([
                'return_date' => now(),
                'status'      => 'returned',
                // CIR3: who took the book back (librarian_id is who lent it)
                'returned_by' => Librarian::where('user_id', $request->user()->id)->value('id'),
            ]);

            $copyStatus = $condition === 'lost' ? 'lost' : ($condition === 'damaged' ? 'damaged' : 'available');
            $borrow->bookCopy->update(['status' => $copyStatus]);

            if ($copyStatus === 'available') {
                $borrow->bookCopy->book()->increment('available_qty');

                app(\App\Services\ReservationService::class)
                    ->promoteNextInQueue($borrow->bookCopy->book_id);
            }

            $createdFines = [];

            // 05/12: the overdue fine may already exist (charged daily while late):
            // bring it up to today, by the member type's fine per day, without charging twice.
            if ($daysLate > 0) {
                $before = Fine::where('borrow_id', $borrow->id)->where('reason', 'overdue')->where('status', 'unpaid')->value('amount');
                $overdueFine = app(\App\Services\OverdueFineService::class)->accrue($borrow);
                if ($overdueFine && (float) $overdueFine->amount !== (float) $before) {
                    $createdFines[] = $overdueFine;
                }
            }

            if ($condition === 'damaged') {
                $createdFines[] = Fine::create([
                    'borrow_id' => $borrow->id,
                    'amount'    => (float) $request->input('damage_fee', \App\Support\FineRules::damaged()),
                    'reason'    => 'damaged',
                    'status'    => 'unpaid',
                    'notes'     => $request->input('notes'),
                ]);
            }

            if ($condition === 'lost') {
                // Settings -> Fine rules: book price (or the default) + processing fee
                $lostFeeKhr = $request->input('lost_fee', \App\Support\FineRules::lost($borrow->bookCopy->book));
                $createdFines[] = Fine::create([
                    'borrow_id' => $borrow->id,
                    'amount'    => (float) $lostFeeKhr,
                    'reason'    => 'lost',
                    'status'    => 'unpaid',
                    'notes'     => $request->input('notes'),
                ]);
            }

            $totalFine = collect($createdFines)->sum('amount'); // riel

            if ($totalFine > 0) {
                $locale = $this->memberLocale($borrow->member->user_id);
                Notification::create([
                    'user_id' => $borrow->member->user_id,
                    'title'   => __('loan.NOTIFY_FINE_TITLE', [], $locale),
                    'message' => __('loan.NOTIFY_FINE_MESSAGE', [
                        'amount' => number_format($totalFine),
                        'title'  => $borrow->bookCopy->book->title,
                    ], $locale),
                    'type'    => 'fine',
                    'link'    => '/my-fines',
                    'is_read' => false,
                    'sent_at' => now(),
                ]);
            }

            return response()->json([
                'message' => $totalFine > 0
                    ? __('loan.RETURNED_WITH_FINES', ['amount' => number_format($totalFine)])
                    : __('loan.RETURNED'),
                'data' => $borrow->fresh()->load(['member.user', 'bookCopy.book.category', 'returnedBy.user', 'fines']),
            ]);
        });
    }

    /** CIR2: the member's chosen language (Settings → Preferences), Khmer by default. */
    private function memberLocale(?int $userId): string
    {
        $lang = $userId ? UserPreference::where('user_id', $userId)->value('language') : null;

        return in_array($lang, ['km', 'en'], true) ? $lang : 'km';
    }
}
