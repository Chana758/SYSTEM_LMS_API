<?php

namespace App\Support;

/**
 * 05/12: one way to write a Cambodian phone number, so the same person cannot sign up twice
 * with "+855 97 232 4523" and "097 232 4523". Other countries keep their "+" form.
 */
class Phone
{
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        $plus = str_starts_with(trim($phone), '+') || str_starts_with($digits, '00');
        $digits = preg_replace('/^00/', '', $digits);

        if (str_starts_with($digits, '855')) {
            return '0' . ltrim(substr($digits, 3), '0');
        }

        return $plus ? '+' . $digits : $digits;
    }
}
