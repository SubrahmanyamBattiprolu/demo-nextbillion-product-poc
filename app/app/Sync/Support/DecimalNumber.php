<?php

namespace App\Sync\Support;

/**
 * Exact, locale- and ini-independent handling of decimal numbers.
 *
 * Canonical form: optional "-", integer part without leading zeros, and a
 * fraction without trailing zeros; no exponent, no "+", no "-0".
 * Examples: 5 → "5", 5.0 → "5", 129.90 → "129.9", "007" → "7", 1.0E-7 → "0.0000001".
 */
final class DecimalNumber
{
    private const STRING_PATTERN = '/^-?\d+(\.\d+)?$/';

    /**
     * Canonical string for an int, a finite float, or a plain decimal string
     * ("12", "-0.50"). Returns null for anything else, including bools, "1e3",
     * " 1", "+1", ".5", "1." and non-finite floats.
     */
    public static function canonical(mixed $value): ?string
    {
        if (is_int($value)) {
            $string = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }
            $string = self::floatToString($value);
        } elseif (is_string($value) && preg_match(self::STRING_PATTERN, $value) === 1) {
            $string = $value;
        } else {
            return null;
        }

        $negative = str_starts_with($string, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($string, '-'), 2), 2, '');
        $integer = ltrim($integer, '0') === '' ? '0' : ltrim($integer, '0');
        $fraction = rtrim($fraction, '0');
        $result = $fraction === '' ? $integer : "{$integer}.{$fraction}";

        return ($negative && $result !== '0') ? "-{$result}" : $result;
    }

    /** Compare two canonical decimal strings: -1, 0 or 1. */
    public static function compare(string $a, string $b): int
    {
        $aNegative = str_starts_with($a, '-');
        $bNegative = str_starts_with($b, '-');

        if ($aNegative !== $bNegative) {
            return $aNegative ? -1 : 1;
        }

        $result = self::compareAbsolute(ltrim($a, '-'), ltrim($b, '-'));

        return $aNegative ? -$result : $result;
    }

    private static function compareAbsolute(string $a, string $b): int
    {
        [$aInt, $aFrac] = array_pad(explode('.', $a, 2), 2, '');
        [$bInt, $bFrac] = array_pad(explode('.', $b, 2), 2, '');

        if (strlen($aInt) !== strlen($bInt)) {
            return strlen($aInt) <=> strlen($bInt);
        }
        if (($cmp = strcmp($aInt, $bInt)) !== 0) {
            return $cmp <=> 0;
        }

        $length = max(strlen($aFrac), strlen($bFrac));

        return strcmp(str_pad($aFrac, $length, '0'), str_pad($bFrac, $length, '0')) <=> 0;
    }

    /**
     * Shortest representation that round-trips to the same float, without
     * relying on the "precision"/"serialize_precision" ini settings.
     */
    private static function floatToString(float $value): string
    {
        if ($value == 0.0) {
            return '0';
        }

        $string = '';
        for ($precision = 1; $precision <= 17; $precision++) {
            $string = sprintf("%.{$precision}G", $value);
            if ((float) $string === $value) {
                break;
            }
        }

        return self::expandExponent($string);
    }

    private static function expandExponent(string $string): string
    {
        preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:E([+-]\d+))?$/i', $string, $m);

        $sign = $m[1];
        $digits = $m[2].($m[3] ?? '');
        $point = strlen($m[2]) + (int) ($m[4] ?? 0);

        if ($point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }
        if ($point >= strlen($digits)) {
            return $sign.$digits.str_repeat('0', $point - strlen($digits));
        }

        return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
    }
}
