<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BookReview;
use App\Models\Member;
use Illuminate\Http\Request;
use App\Models\BorrowTransaction;

class BookReviewController extends Controller
{
    /** List a book's reviews, newest first, 10 per page. */
    public function index(Book $book)
    {
        return response()->json(
            $book->reviews()->with('member.user')->latest()->paginate(10)
        );
    }

    /** Add or update the member's review of a book, then refresh the book's rating. */
    public function store(Request $request, Book $book)
    {
        $validated = $request->validate([
            'rating'  => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $member = Member::where('user_id', $request->user()->id)->first();

        if (!$member) {
            return response()->json(['message' => 'This user is not a member.'], 403);
        }

        if (!self::hasBorrowed($member->id, $book->id)) {
            return response()->json([
                'code'    => 'NOT_BORROWED',
                'message' => 'You can only review books you have borrowed.',
            ], 403);
        }

        $review = BookReview::updateOrCreate(
            ['book_id' => $book->id, 'member_id' => $member->id],
            $validated
        );

        $this->recalculateRating($book);

        return response()->json([
            'message' => 'Review submitted successfully.',
            'review'  => $review->load('member.user'),
        ], 201);
    }

    /** Delete a review: members delete their own, admin/librarian can remove any (moderation). */
    public function destroy(Request $request, BookReview $review)
    {
        $user    = $request->user();
        $isStaff = in_array(optional($user->role)->name, ['admin', 'librarian'], true);
        $member  = Member::where('user_id', $user->id)->first();
        $isOwner = $member && (int) $review->member_id === (int) $member->id;

        if (!$isOwner && !$isStaff) {
            return response()->json([
                'code'    => 'NOT_OWNER',
                'message' => 'You can only delete your own review.',
            ], 403);
        }

        $book = Book::withTrashed()->find($review->book_id);
        $review->delete();

        if ($book) {
            $this->recalculateRating($book);
        }

        return response()->json(['message' => 'Review deleted successfully.']);
    }

    /** True when the member has ever borrowed a copy of this book (copy may be removed since). */
    public static function hasBorrowed(int $memberId, int $bookId): bool
    {
        return BorrowTransaction::where('member_id', $memberId)
            ->whereHas('bookCopy', fn ($q) => $q->withTrashed()->where('book_id', $bookId))
            ->exists();
    }

    /** Recalculate the book's average rating and review count from all its reviews. */
    private function recalculateRating(Book $book): void
    {
        $stats = $book->reviews()->selectRaw('AVG(rating) as avg_rating, COUNT(*) as total')->first();

        $book->update([
            'rating_avg'   => round($stats->avg_rating ?? 0, 2),
            'rating_count' => $stats->total ?? 0,
        ]);
    }
}