<?php

namespace App\Services;

use App\Models\Ebook;
use App\Models\User;

/** One user's e-book access, worked out once per request by EbookAccess::for(). */
final class EbookReader
{
    public const OK = 'ok';
    public const FORBIDDEN = 'forbidden';         // inactive account or wrong access_type
    public const PASS_REQUIRED = 'pass_required'; // paid e-book, no pass

    public function __construct(
        public readonly ?User $user,
        public readonly bool $staff,
        public readonly bool $schoolFree,
        public readonly bool $hasPass,
    ) {
    }

    public function decide(Ebook $ebook): string
    {
        if (! $ebook->canBeReadBy($this->user)) {
            return self::FORBIDDEN;
        }

        if (! $ebook->is_paid || $this->staff || $this->schoolFree || $this->hasPass) {
            return self::OK;
        }

        return self::PASS_REQUIRED;
    }

    public function canRead(Ebook $ebook): bool
    {
        return $this->decide($ebook) === self::OK;
    }
}
