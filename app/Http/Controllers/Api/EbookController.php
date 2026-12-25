<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Ebook;
use App\Models\EbookReadingProgress;
use App\Services\EbookAccess;
use App\Services\EbookReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class EbookController extends Controller
{
    public function __construct(private EbookAccess $access)
    {
    }

    /** List e-books with search, category and format filters, based on access rules. */
    public function index(Request $request)
    {
        $user = $request->user();
        $isStaff = in_array($user->role?->name, ['admin', 'librarian']);

        $query = Ebook::with('book.category');

        if (!$isStaff) {
            $query->whereIn('access_type', ['public', 'member_only']);
        }

        // Title or author, upper/lower case ignored (Postgres "like" is case-sensitive).
        if ($request->filled('search')) {
            $search = '%' . addcslashes(mb_substr(trim((string) $request->input('search')), 0, 100), '%_\\') . '%';
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->whereHas('book', fn ($q) => $q->where(
                fn ($w) => $w->where('title', $op, $search)->orWhere('author', $op, $search)
            ));
        }

        if ($request->filled('category_id')) {
            $query->whereHas('book', fn ($q) => $q->where('category_id', $request->category_id));
        }

        if ($request->filled('format')) {
            $query->where('format', $request->format);
        }

        // Newest first; id keeps the order stable across pages.
        $query->orderByDesc('id');

        $page = $query->paginate($request->get('per_page', 12));

        // B8.3: pass, verified status and the school setting are read once, not once per book
        $reader = $this->access->for($user);
        $page->getCollection()->each(fn (Ebook $ebook) => $ebook->setAttribute('can_read', $reader->canRead($ebook)));

        return response()->json($page);
    }

    /**
     * Categories for the digital library sidebar: how many e-books each one has
     * (not printed books), and only categories that have at least one e-book.
     */
    public function categories(Request $request)
    {
        $isStaff = in_array($request->user()->role?->name, ['admin', 'librarian']);
        $visible = fn ($q) => $isStaff ? $q : $q->whereIn('access_type', ['public', 'member_only']);

        $categories = Category::query()
            ->select('id', 'name')
            ->withCount(['ebooks' => $visible])
            ->whereHas('ebooks', $visible)
            ->orderBy('name')
            ->get();

        return response()->json($categories);
    }

    /** Show one e-book with the user's reading progress, without exposing the file path. */
    public function show(Request $request, Ebook $ebook)
    {
        // A paid book without a pass still shows its information, with can_read = false
        $reader = $this->access->for($request->user());
        if ($reader->decide($ebook) === EbookReader::FORBIDDEN) {
            $this->deny(EbookReader::FORBIDDEN);
        }

        $ebook->increment('view_count');

        $data = $ebook->load('book.category')->toArray();

        // Never leak the raw storage path to the client.
        unset($data['file_url']);

        $data['can_read'] = $reader->canRead($ebook);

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
     * The file for the in-app reader. Needs the user's login token (no shareable link) and
     * re-checks permission on every request. Always "inline": this route never acts as a
     * download, and reading works even when downloading is off (EB1).
     */
    public function file(Request $request, Ebook $ebook)
    {
        $this->authorizeRead($request, $ebook);

        return $this->fileResponse($ebook, 'inline', 'ebook-' . $ebook->id . '.' . $ebook->format);
    }

    /**
     * Save the file, named after the book title. Needs the login token, read permission
     * AND a downloadable e-book (staff switch on + free license), checked on every request.
     */
    public function download(Request $request, Ebook $ebook)
    {
        $this->authorizeRead($request, $ebook);

        if (!$ebook->canDownload()) {
            return response()->json([
                'code'    => 'NOT_DOWNLOADABLE',
                'message' => 'This e-book can be read online but not downloaded.',
            ], 403);
        }

        $ebook->loadMissing('book');
        $response = $this->fileResponse($ebook, 'attachment', $ebook->downloadFileName());
        $ebook->increment('download_count');

        return $response;
    }

    /** Reading, file, download and progress: checked on the server on every request. */
    private function authorizeRead(Request $request, Ebook $ebook): void
    {
        $decision = $this->access->for($request->user())->decide($ebook);

        if ($decision !== EbookReader::OK) {
            $this->deny($decision);
        }
    }

    private function deny(string $decision): never
    {
        if ($decision === EbookReader::PASS_REQUIRED) {
            abort(response()->json([
                'code'    => 'EBOOK_PASS_REQUIRED',
                'message' => __('ebook_pass.PASS_REQUIRED'),
            ], 402));
        }

        abort(response()->json([
            'code'    => 'EBOOK_FORBIDDEN',
            'message' => 'You do not have access to this e-book.',
        ], 403));
    }

    /** B8.3: a public-domain book can never be paid. Checked on the final values. */
    private function assertPaidAllowed(string $licenseType, bool $isPaid): void
    {
        if ($isPaid && $licenseType === 'public_domain') {
            throw ValidationException::withMessages(['is_paid' => __('ebook_pass.PUBLIC_DOMAIN_NOT_PAID')]);
        }
    }

    private const MIME_TYPES = [
        'pdf'  => 'application/pdf',
        'epub' => 'application/epub+zip',
        'mobi' => 'application/x-mobipocket-ebook',
    ];

    private function fileResponse(Ebook $ebook, string $disposition, string $fileName)
    {
        $disk = Storage::disk('local');
        if (!$ebook->file_url || !$disk->exists($ebook->file_url)) {
            abort(response()->json(['code' => 'FILE_MISSING', 'message' => 'File not found.'], 404));
        }

        // filename* carries the UTF-8 (Khmer) title; the plain filename is an ASCII fallback.
        $fallback = 'ebook-' . $ebook->id . '.' . $ebook->format;

        return $disk->response($ebook->file_url, null, [
            'Content-Type'           => self::MIME_TYPES[$ebook->format] ?? 'application/octet-stream',
            'Content-Disposition'    => HeaderUtils::makeDisposition($disposition, $fileName, $fallback),
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Get the logged-in user's saved reading progress (defaults to page 1, 0%). */
    public function getProgress(Request $request, Ebook $ebook)
    {
        $this->authorizeRead($request, $ebook);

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
        $this->authorizeRead($request, $ebook);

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
            'file'            => ['required', ...$this->fileRules($request->input('format'))],
            'format'          => ['required', 'in:pdf,epub,mobi'],
            'is_downloadable' => ['boolean'],
            'access_type'     => ['required', 'in:public,member_only'],
            'license_type'    => ['sometimes', 'in:' . implode(',', Ebook::LICENSE_TYPES)],
            'is_paid'         => ['sometimes', 'boolean'],
        ], $this->fileMessages());

        $license = $validated['license_type'] ?? 'school';
        $isPaid = (bool) ($validated['is_paid'] ?? false);
        $this->assertPaidAllowed($license, $isPaid);

        // Store privately — NOT the public disk, so files can't be guessed/accessed directly.
        $path = $request->file('file')->store('ebooks', 'local');

        $ebook = Ebook::create([
            'book_id'         => $validated['book_id'],
            'file_url'        => $path,
            'format'          => $validated['format'],
            'file_size'       => $request->file('file')->getSize(),
            // EB1: off unless staff allow it, and never for an author's licensed book or a paid one
            'is_downloadable' => ! $isPaid && Ebook::downloadableFor($license, (bool) ($validated['is_downloadable'] ?? false)),
            'access_type'     => $validated['access_type'],
            'license_type'    => $license,
            'is_paid'         => $isPaid,
        ]);

        return response()->json([
            'message' => 'E-book added successfully.',
            'data'    => $ebook->load('book.category'),
        ], 201);
    }

    /** Update an e-book and replace its file if a new one is uploaded. */
    public function update(Request $request, Ebook $ebook)
    {
        // A new file must match the new format, or the current one when the format is not changed.
        // Changing only the format (no new file) would leave a file that does not match it.
        $validated = $request->validate([
            'file'            => ['sometimes', ...$this->fileRules($request->input('format', $ebook->format))],
            'format'          => ['sometimes', 'in:pdf,epub,mobi', Rule::when(
                !$request->hasFile('file'), [Rule::in([$ebook->format])]
            )],
            'is_downloadable' => ['sometimes', 'boolean'],
            'access_type'     => ['sometimes', 'in:public,member_only'],
            'license_type'    => ['sometimes', 'in:' . implode(',', Ebook::LICENSE_TYPES)],
            'is_paid'         => ['sometimes', 'boolean'],
        ], $this->fileMessages() + [
            'format.in' => 'To change the format, upload a new file in that format.',
        ]);

        // Final values = what was sent, merged with what is saved. Changing only the
        // license must not leave a paid public-domain book.
        $license = $validated['license_type'] ?? $ebook->license_type ?? 'school';
        $isPaid = (bool) ($validated['is_paid'] ?? $ebook->is_paid);
        $this->assertPaidAllowed($license, $isPaid);

        // Switching a book to "licensed" or to paid also switches its download off.
        $validated['is_downloadable'] = ! $isPaid && Ebook::downloadableFor(
            $license,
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

    /**
     * The uploaded file must really be the chosen format: right extension AND content
     * (mimes looks inside the file, so a renamed EPUB is not accepted as a PDF).
     */
    private function fileRules(?string $format): array
    {
        $format = in_array($format, ['pdf', 'epub', 'mobi'], true) ? $format : 'pdf,epub,mobi';

        return ['file', 'max:51200', "extensions:{$format}", "mimes:{$format}"]; // 50MB max
    }

    private function fileMessages(): array
    {
        return [
            'file.extensions' => 'The file type does not match the format (:values).',
            'file.mimes'      => 'The file content is not a valid :values file.',
        ];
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