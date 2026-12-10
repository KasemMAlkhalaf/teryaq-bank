<?php

namespace App\Shared\Support;

/**
 * Syrian mobile numbers: 9 followed by 8 digits after the country code.
 * Accepts the ways people type them — 0912345678, 912345678, +963912345678,
 * 00963912345678, with spaces/dashes, and Arabic-Indic digits — and
 * normalizes to E.164 (+963912345678). Same rules as the Teryaq Maps API,
 * so one number means one person across the ecosystem.
 */
final class SyrianPhone
{
    public const PATTERN = '/^\+9639\d{8}$/';

    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $digits = preg_replace('/[\s\-().]/u', '', self::westernDigits($input));

        if (preg_match('/^(?:\+|00)?963(9\d{8})$/', $digits, $m)
            || preg_match('/^0?(9\d{8})$/', $digits, $m)) {
            return '+963'.$m[1];
        }

        return null;
    }

    /** Arabic-Indic (٠-٩) and Persian (۰-۹) digits to 0-9, e.g. for SMS codes typed on an Arabic keyboard. */
    public static function westernDigits(string $input): string
    {
        return strtr($input, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    /** +963912345678 -> "0912 345 678", the way Syrians read numbers. */
    public static function format(?string $e164): string
    {
        if ($e164 === null || ! preg_match('/^\+963(9\d{2})(\d{3})(\d{3})$/', $e164, $m)) {
            return (string) $e164;
        }

        return "0{$m[1]} {$m[2]} {$m[3]}";
    }
}
