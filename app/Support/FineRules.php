<?php

namespace App\Support;

use App\Models\Book;
use App\Models\Setting;

/**
 * 05/12: how much each problem costs, set by the admin (Settings → Fine rules).
 * Overdue is per day and per membership type (Membership types page), not here.
 */
class FineRules
{
    public const DEFAULTS = [
        'damaged'        => 5000,
        'lost_default'   => 15000,
        'lost_use_price' => true,
        'lost_fee'       => 0,
        'others'         => [],
    ];

    public static function all(): array
    {
        $saved = Setting::get('fine_rules');

        return array_replace(self::DEFAULTS, is_array($saved) ? $saved : []);
    }

    public static function save(array $rules): array
    {
        $clean = [
            'damaged'        => (int) $rules['damaged'],
            'lost_default'   => (int) $rules['lost_default'],
            'lost_use_price' => (bool) $rules['lost_use_price'],
            'lost_fee'       => (int) ($rules['lost_fee'] ?? 0),
            'others'         => array_values(array_map(fn ($o) => [
                'label'  => trim((string) $o['label']),
                'amount' => (int) $o['amount'],
            ], $rules['others'] ?? [])),
        ];
        Setting::set('fine_rules', $clean, 'json', 'payment_settings');

        return $clean;
    }

    public static function damaged(): int
    {
        return (int) self::all()['damaged'];
    }

    /** Lost book: its price (when set and allowed) or the default, plus the processing fee. */
    public static function lost(?Book $book = null): int
    {
        $r = self::all();
        $price = (float) ($book?->price ?? 0);
        $base = $r['lost_use_price'] && $price >= 100 ? $price : (float) $r['lost_default'];

        return (int) round($base + (int) $r['lost_fee']);
    }
}
