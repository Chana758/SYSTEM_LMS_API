<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ebook extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'book_id',
        'file_url',
        'format',
        'file_size',
        'download_count',
        'view_count',
        'is_downloadable',
        'access_type',
        'license_type',
        'is_paid',
    ];

    /** B8.1: rights types; only the free ones may ever be downloaded. */
    public const LICENSE_TYPES = ['public_domain', 'school', 'licensed'];
    public const DOWNLOADABLE_LICENSES = ['public_domain', 'school'];

    protected $casts = [
        'is_downloadable' => 'boolean',
        'is_paid'         => 'boolean',
        'file_size'       => 'integer',
        'download_count'  => 'integer',
        'view_count'      => 'integer',
    ];
    protected $hidden = ['file_url'];

    /** Lets the UI hide the Download button without repeating the rule. */
    protected $appends = ['can_download'];

    public function getCanDownloadAttribute(): bool
    {
        return $this->canDownload();
    }

    /**
     * Downloads need the staff switch on AND a free license (an author's book is read online only).
     * A paid e-book (B8.3) is online only for everyone, pass holders and admins included.
     */
    public function canDownload(): bool
    {
        return $this->is_downloadable
            && ! $this->is_paid
            && in_array($this->license_type ?? 'school', self::DOWNLOADABLE_LICENSES, true);
    }

    /**
     * Who may open this e-book at all (details, reading, downloading). Checked on every request.
     *  - only active accounts (not inactive / suspended)
     *  - staff: every e-book
     *  - "public": every logged-in user; "member_only": members
     */
    public function canBeReadBy(?User $user): bool
    {
        if (! $user || $user->status !== 'active') {
            return false;
        }

        $role = $user->role?->name;
        if (in_array($role, ['admin', 'librarian'], true)) {
            return true;
        }

        return match ($this->access_type) {
            'public' => true,
            'member_only' => $role === 'member',
            default => false,
        };
    }

    /** File name for saving: the book title (Khmer kept), minus characters file systems refuse. */
    public function downloadFileName(): string
    {
        $title = (string) ($this->book?->title ?? '');
        $title = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', $title) ?? '';
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '', " .");
        $title = mb_substr($title, 0, 150);

        return ($title !== '' ? $title : 'ebook-' . $this->id) . '.' . $this->format;
    }

    /** A licensed book can never be stored as downloadable, whatever the form sent. */
    public static function downloadableFor(string $licenseType, bool $requested): bool
    {
        return $requested && in_array($licenseType, self::DOWNLOADABLE_LICENSES, true);
    }

    public function book()
    {
        return $this->belongsTo(Book::class);
    }

    public function readingProgress()
    {
        return $this->hasMany(EbookReadingProgress::class);
    }

    public function favorites()
    {
        return $this->hasMany(EbookFavorite::class);
    }
}