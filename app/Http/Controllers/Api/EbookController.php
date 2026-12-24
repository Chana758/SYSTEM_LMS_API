<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ebook;
use App\Models\EbookReadingProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class EbookController extends Controller
{
    /** List e-books with search, category and format filters, based on access rules. */
    public function index(Request $request)
    {
        $user = $request->user();
        $isStaff = in_array($user->role, ['admin', 'librarian']);

        $query = Ebook::with('book.category');

        if (!$isStaff) {
            $query->whereIn('access_type', ['public', 'member_only']);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('book', fn ($q) => $q->where('title', 'like', "%{$search}%"));
        }

        if ($request->filled('category_id')) {
            $query->whereHas('book', fn ($q) => $q->where('category_id', $request->category_id));
        }

        if ($request->filled('format')) {
            $query->where('format', $request->format);
        }

        return response()->json($query->paginate($request->get('per_page', 12)));
    }

    /** Show one e-book with the user's reading progress, without exposing the file path. */
    public function show(Request $request, Ebook $ebook)
    {
        $ebook->increment('view_count');

        $data = $ebook->load('book.category')->toArray();

        // Never leak the raw storage path to the client.
        unset($data['file_url']);

        // Attach current user's reading progress (if any) for convenience.
        $progress = EbookReadingProgress::where('user_id', $request->user()->id)
            ->where('ebook_id', $ebook->id)
            ->first();

        $data['reading_progress'] = $progress ? [
            'last_page'    => $progress->last_page,
            'percentage'   => (float) $progress->percentage,
            'last_read_at' => $progress->last_read_at,
        ] : null;

        return response()->json($data);
    }

    /**
     * Issue a 10-minute signed URL so the in-app reader can open the file.
     * Reading online is allowed for every e-book the user can see, even when
     * downloading is not (EB1), so this is separate from download().
     */
    public function read(Request $request, Ebook $ebook)
    {
        return response()->json($this->signedFile($ebook));
    }

    /** Issue a 10-minute signed URL to save the file, only if this e-book may be downloaded. */
    public function download(Request $request, Ebook $ebook)
    {
        if (!$ebook->canDownload()) {
            return response()->json([
                'code'    => 'NOT_DOWNLOADABLE',
                'message' => 'This e-book can be read online but not downloaded.',
            ], 403);
        }

        $ebook->increment('download_count');

        return response()->json($this->signedFile($ebook));
    }

    private function signedFile(Ebook $ebook): array
    {
        return [
            'file_url' => URL::temporarySignedRoute('ebooks.stream', now()->addMinutes(10), ['ebook' => $ebook->id]),
            'format'   => $ebook->format,
            'expires_in_minutes' => 10,
        ];
    }

    /** Serve the actual file; only reachable through a valid signed URL. */
    public function stream(Request $request, Ebook $ebook)
    {
        if (!$request->hasValidSignature()) {
            abort(403, 'Invalid or expired link.');
        }

        if (!Storage::disk('local')->exists($ebook->file_url)) {
            abort(404, 'File not found.');
        }

        return Storage::disk('local')->response($ebook->file_url);
    }

    /** Get the logged-in user's saved reading progress (defaults to page 1, 0%). */
    public function getProgress(Request $request, Ebook $ebook)
    {
        $progress = EbookReadingProgress::where('user_id', $request->user()->id)
            ->where('ebook_id', $ebook->id)
            ->first();

        return response()->json($progress ?: [
            'last_page'  => 1,
            'percentage' => 0,
        ]);
    }

    /** Save or update the logged-in user's reading progress. */
    public function updateProgress(Request $request, Ebook $ebook)
    {
        $validated = $request->validate([
            'last_page'  => ['required', 'integer', 'min:1'],
            'percentage' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $progress = EbookReadingProgress::updateOrCreate(
            ['user_id' => $request->user()->id, 'ebook_id' => $ebook->id],
            [
                'last_page'    => $validated['last_page'],
                'percentage'   => $validated['percentage'],
                'last_read_at' => now(),
            ]
        );

        return response()->json(['message' => 'Progress saved.', 'data' => $progress]);
    }

    /** Upload and create a new e-book, stored privately. */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'book_id'         => ['required', 'exists:books,id'],
            'file'            => ['required', 'file', 'mimes:pdf,epub,mobi', 'max:51200'], // 50MB max
            'format'          => ['required', 'in:pdf,epub,mobi'],
            'is_downloadable' => ['boolean'],
            'access_type'     => ['required', 'in:public,member_only'],
            'license_type'    => ['sometimes', 'in:' . implode(',', Ebook::LICENSE_TYPES)],
        ]);

        $license = $validated['license_type'] ?? 'school';

        // Store privately — NOT the public disk, so files can't be guessed/accessed directly.
        $path = $request->file('file')->store('ebooks', 'local');

        $ebook = Ebook::create([
            'book_id'         => $validated['book_id'],
            'file_url'        => $path,
            'format'          => $validated['format'],
            'file_size'       => $request->file('file')->getSize(),
            // EB1: off unless staff allow it, and never for an author's licensed book
            'is_downloadable' => Ebook::downloadableFor($license, (bool) ($validated['is_downloadable'] ?? false)),
            'access_type'     => $validated['access_type'],
            'license_type'    => $license,
        ]);

        return response()->json([
            'message' => 'E-book added successfully.',
            'data'    => $ebook->load('book.category'),
        ], 201);
    }

    /** Update an e-book and replace its file if a new one is uploaded. */
    public function update(Request $request, Ebook $ebook)
    {
        $validated = $request->validate([
            'file'            => ['sometimes', 'file', 'mimes:pdf,epub,mobi', 'max:51200'],
            'format'          => ['sometimes', 'in:pdf,epub,mobi'],
            'is_downloadable' => ['sometimes', 'boolean'],
            'access_type'     => ['sometimes', 'in:public,member_only'],
            'license_type'    => ['sometimes', 'in:' . implode(',', Ebook::LICENSE_TYPES)],
        ]);

        // Switching a book to "licensed" also switches its download off.
        $validated['is_downloadable'] = Ebook::downloadableFor(
            $validated['license_type'] ?? $ebook->license_type ?? 'school',
            (bool) ($validated['is_downloadable'] ?? $ebook->is_downloadable)
        );

        $oldFile = $ebook->file_url;
        $newFile = null;

        if ($request->hasFile('file')) {
            $newFile = $request->file('file')->store('ebooks', 'local');

            if (!$newFile) {
                return response()->json([
                    'message' => 'Failed to upload e-book file.',
                ], 500);
            }

            $validated['file_url'] = $newFile;
            $validated['file_size'] = $request->file('file')->getSize();

            unset($validated['file']);
        }

        $ebook->update($validated);

        // Delete old file only after the database update succeeds.
        if ($newFile && $oldFile && $oldFile !== $newFile) {
            Storage::disk('local')->delete($oldFile);
        }

        return response()->json([
            'message' => 'E-book updated successfully.',
            'data' => $ebook->fresh()->load('book.category'),
        ]);
    }

    /** Remove an e-book (soft delete). */
    public function destroy(Ebook $ebook)
    {
        $ebook->delete();

        return response()->json([
            'message' => 'E-book removed successfully.',
        ]);
    }
}