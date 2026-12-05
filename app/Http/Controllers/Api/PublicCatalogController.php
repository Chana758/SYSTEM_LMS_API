<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * B6.5 Public catalogue (OPAC): anyone can search books and see if a copy is on the shelf,
 * without logging in. Only safe fields are returned (no price, no acquisition data, no borrowers).
 */
class PublicCatalogController extends Controller
{
    private const FIELDS = [
        'id', 'title', 'author', 'isbn', 'publisher', 'publish_year', 'language', 'edition', 'pages',
        'category_id', 'cover_image', 'total_qty', 'available_qty', 'shelf_location', 'rating_avg', 'rating_count',
    ];

    public function index(Request $request)
    {
        $query = Book::query()->select(self::FIELDS)->with('category:id,name');

        if ($request->filled('search')) {
            $search = mb_substr(trim((string) $request->input('search')), 0, 100);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(fn ($q) => $q->where('title', $op, "%{$search}%")
                ->orWhere('author', $op, "%{$search}%")
                ->orWhere('isbn', $op, "%{$search}%"));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->input('category_id'));
        }
        if ($request->boolean('available')) {
            $query->where('available_qty', '>', 0);
        }

        match ($request->input('sort')) {
            'popular' => $query->withCount('borrows')->orderByDesc('borrows_count')->orderBy('title'),
            'title' => $query->orderBy('title'),
            default => $query->latest('id'),
        };

        $perPage = max(1, min((int) $request->input('per_page', 24), 48));

        return response()->json($query->paginate($perPage));
    }

    public function show(int $id)
    {
        $book = Book::query()
            ->select(array_merge(self::FIELDS, ['description']))
            ->with('category:id,name')
            ->findOrFail($id);

        return response()->json(['data' => $book]);
    }

    public function categories()
    {
        return response()->json(
            Category::query()->select('id', 'name')->withCount('books')->orderBy('name')->get()
        );
    }
}
