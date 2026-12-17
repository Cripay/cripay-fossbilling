<?php

/**
 * Decimal amounts written as strings ("25.00", "25", "0.5"), compared without floating point.
 *
 * Generated from plugins/billing-core/src (copied into each gateway by scripts/sync.php).
 *
 * @license MIT
 */

namespace Cripay\FOSSBilling\Core;

final class Money
{
    /**
     * The canonical form of a non-negative decimal string: no leading zeros in the whole part and no trailing zeros
     * in the fraction ("025.50" → "25.5", "25.00" → "25"). Null when the value is not such a string.
     *
     * @param mixed $value Amount.
     */
    public static function normalize($value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $m)) {
            return null;
        }
        $whole = ltrim($m[1], '0');
        $frac = isset($m[2]) ? rtrim($m[2], '0') : '';
        if ($whole === '') {
            $whole = '0';
        }

        return $frac === '' ? $whole : $whole . '.' . $frac;
    }

    /**
     * Compares two decimal strings: -1, 0 or 1. Null when either is not a decimal string.
     *
     * @param mixed $a First amount.
     * @param mixed $b Second amount.
     */
    public static function compare($a, $b): ?int
    {
        $a = self::normalize($a);
        $b = self::normalize($b);
        if ($a === null || $b === null) {
            return null;
        }
        $aParts = explode('.', $a . '.');
        $bParts = explode('.', $b . '.');
        if (strlen($aParts[0]) !== strlen($bParts[0])) {
            return strlen($aParts[0]) < strlen($bParts[0]) ? -1 : 1;
        }
        $width = max(strlen($aParts[1]), strlen($bParts[1]));
        $cmp = strcmp($aParts[0] . str_pad($aParts[1], $width, '0'), $bParts[0] . str_pad($bParts[1], $width, '0'));

        return $cmp === 0 ? 0 : ($cmp < 0 ? -1 : 1);
    }

    /**
     * True when a string of digits (an amount in an asset's smallest unit) is greater than zero.
     *
     * @param mixed $units Amount in minor units.
     */
    public static function unitsPositive($units): bool
    {
        return is_string($units) && preg_match('/^\d*[1-9]\d*$/', $units) === 1;
    }

    /**
     * A panel's amount (billing panels keep money as floats or decimal strings) as the two-decimal string Cripay's
     * API takes ("25.00"). Rounded half up to cents, the precision every panel bills in. Null for a negative,
     * non-numeric or non-finite value.
     *
     * @param mixed $amount Amount from the panel.
     */
    public static function fromPanel($amount): ?string
    {
        if (is_string($amount)) {
            $amount = trim($amount);
            if (preg_match('/^\d+(?:\.\d+)?$/', $amount) !== 1) {
                return null;
            }
            // Exact for decimal strings: round the third decimal half up without going through a float.
            [$whole, $frac] = array_pad(explode('.', $amount, 2), 2, '');
            $frac = str_pad($frac, 3, '0');
            $cents = ltrim($whole, '0') . substr($frac, 0, 2);
            $cents = $cents === '' ? '0' : $cents;
            if ((int) $frac[2] >= 5) {
                $cents = self::incrementDigits($cents);
            }
            $cents = str_pad($cents, 3, '0', STR_PAD_LEFT);

            return substr($cents, 0, -2) . '.' . substr($cents, -2);
        }
        if (!is_int($amount) && !is_float($amount)) {
            return null;
        }
        if (!is_finite((float) $amount) || $amount < 0) {
            return null;
        }

        return number_format(round((float) $amount, 2), 2, '.', '');
    }

    /**
     * A decimal string as a float for a panel API that only takes numbers. Exact for amounts with two decimals up to
     * 2^53 cents, far above any invoice.
     *
     * @param string $amount Decimal string.
     */
    public static function toFloat(string $amount): float
    {
        return (float) $amount;
    }

    /**
     * Adds one to a string of digits.
     *
     * @param string $digits Digits.
     */
    private static function incrementDigits(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }
            $digits[$i] = '0';
            $i--;
        }

        return '1' . $digits;
    }
}
