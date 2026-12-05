<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\UpdateBookCopyRequest;
use App\Models\Book;
use App\Models\BookCopy;
use App\Services\ReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BookCopyController extends Controller
{
    /** Inject the reservation service used to promote the waiting queue. */
    public function __construct(protected ReservationService $reservations)
    {
    }

    /** Update a copy (status, condition, notes), log the status change, and sync book stock. */
    /**
     * GET /book-copies/labels: copies to print barcode stickers for.
     * ?book_id= one book · ?ids=1,2 · ?unprinted=1 only copies without a sticker · ?search= title/barcode
     */
    public function labels(Request $request)
    {
        $query = BookCopy::query()
            ->with('book:id,title,author,shelf_location')
            ->whereNotIn('status', ['lost', 'archived']);

        if ($request->filled('book_id')) {
            $query->where('book_id', (int) $request->book_id);
        }
        if ($request->filled('ids')) {
            $query->whereIn('id', array_filter(array_map('intval', explode(',', (string) $request->ids))));
        }
        if ($request->boolean('unprinted')) {
            $query->whereNull('label_printed_at');
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn ($q) => $q->where('barcode', 'ilike', "%{$s}%")
                ->orWhereHas('book', fn ($b) => $b->where('title', 'ilike', "%{$s}%")));
        }

        $copies = $query->orderBy('book_id')->orderBy('id')->limit(500)
            ->get(['id', 'book_id', 'barcode', 'shelf_location', 'status', 'label_printed_at', 'created_at']);

        return response()->json([
            'data'      => $copies,
            'unprinted' => BookCopy::whereNull('label_printed_at')->whereNotIn('status', ['lost', 'archived'])->count(),
        ]);
    }

    /** POST /book-copies/labels/printed {ids: []}: stickers printed and stuck on. */
    public function markLabelsPrinted(Request $request)
    {
        $data = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
        ]);

        $count = BookCopy::whereIn('id', $data['ids'])->update(['label_printed_at' => now()]);

        return response()->json(['message' => "Marked {$count} labels as printed.", 'count' => $count]);
    }

    public function update(UpdateBookCopyRequest $request, BookCopy $copy)
    {
        return DB::transaction(function () use ($request, $copy) {
            $copy = BookCopy::whereKey($copy->id)->lockForUpdate()->firstOrFail();
            $data = $request->validated();

            if ($copy->status === 'borrowed' && isset($data['status'])) {
                return response()->json([
                    'message' => 'This copy is currently borrowed. Return it first.',
                ], 422);
            }

            // A barcode typed/scanned from the book itself is already on the book: no label to print
            if (isset($data['barcode']) && $data['barcode'] !== $copy->barcode) {
                $data['label_printed_at'] = now();
            }

            $oldStatus = $copy->status;
            $reason = $data['reason'] ?? null;
            unset($data['reason']);

            if (isset($data['status']) && $data['status'] !== $oldStatus) {
                // Keep the physical condition in step with the status
                if (in_array($data['status'], ['damaged', 'lost'], true) && ! isset($data['condition'])) {
                    $data['condition'] = $data['status'];
                }

                $line = sprintf(
                    '[%s] %s: %s -> %s%s',
                    now()->format('Y-m-d H:i'),
                    $request->user()->name,
                    $oldStatus,
                    $data['status'],
                    $reason ? " ({$reason})" : ''
                );
                $base = array_key_exists('notes', $data) ? $data['notes'] : $copy->notes;
                $data['notes'] = trim(($base ? $base . "\n" : '') . $line);
            }

            $copy->update($data);
            $this->syncBookQty($copy->book_id);

            if ($oldStatus !== 'available' && $copy->status === 'available') {
                $this->reservations->promoteNextInQueue($copy->book_id);
            }

            return response()->json([
                'message' => 'Copy updated successfully.',
                'data'    => $copy->fresh(),
            ]);
        });
    }

    /** Remove a copy (soft delete) unless it is currently borrowed, then sync book stock. */
    public function destroy(Request $request, BookCopy $copy)
    {
        return DB::transaction(function () use ($copy) {
            $copy = BookCopy::whereKey($copy->id)->lockForUpdate()->firstOrFail();

            $hasActiveBorrow = $copy->transactions()->whereIn('status', ['borrowed', 'overdue'])->exists();

            if ($copy->status === 'borrowed' || $hasActiveBorrow) {
                return response()->json([
                    'message' => 'This copy is currently borrowed and cannot be removed.',
                ], 422);
            }

            $bookId = $copy->book_id;
            $copy->delete(); // soft delete keeps borrow history
            $this->syncBookQty($bookId);

            return response()->json(['message' => 'Copy removed successfully.']);
        });
    }

    /** Recalculate the book's total and available quantities from its real copies. */
    private function syncBookQty(int $bookId): void
    {
        Book::whereKey($bookId)->update([
            'total_qty'     => BookCopy::where('book_id', $bookId)->count(),
            'available_qty' => BookCopy::where('book_id', $bookId)->where('status', 'available')->count(),
        ]);
    }
}