<?php

declare(strict_types=1);

namespace Jofotara;

/**
 * Exact decimals with 9 places, kept in a 64-bit integer. No extension needed.
 * The limit of 100,000,000 keeps every step inside PHP_INT_MAX.
 */
final class Decimal
{
    public const SCALE = 1_000_000_000;
    public const LIMIT = 100_000_000 * self::SCALE;

    /** Turn a decimal string ("12.5") or a non-negative number into a scaled integer. */
    public static function parse(mixed $value, string $field): int
    {
        $isText = is_string($value) && preg_match('/^[0-9]{1,15}(\.[0-9]{1,9})?$/D', $value) === 1;
        $isNumber = (is_int($value) || (is_float($value) && is_finite($value))) && $value >= 0;
        if (!$isText && !$isNumber) {
            throw new JofotaraError($field, 'must be a non-negative number, or a decimal string with at most 9 decimals');
        }
        if ($isNumber && $value == 0) {
            return 0; // also -0.0
        }
        $text = is_float($value) ? self::shortest($value) : (string) $value;
        if (preg_match('/^([0-9]+)(?:\.([0-9]+))?(?:e([+-][0-9]+))?$/D', $text, $m) !== 1) {
            throw new JofotaraError($field, 'is too large');
        }
        $fraction = $m[2] ?? '';
        $exponent = (int) ($m[3] ?? 0);
        if ($exponent > 15) {
            throw new JofotaraError($field, 'is too large');
        }
        $digits = ltrim($m[1] . $fraction, '0');
        // The position of the decimal point inside $digits after scaling by 10^9.
        $length = strlen($digits) + 9 + $exponent - strlen($fraction);
        if ($digits === '' || $length < 0) {
            return 0;
        }
        if ($length > 18) {
            throw new JofotaraError($field, 'is too large (the limit is 100,000,000)');
        }
        $scaled = (int) substr(str_pad($digits, $length, '0'), 0, $length);
        // Round half up at the ninth decimal.
        if (($digits[$length] ?? '0') >= '5') {
            $scaled++;
        }
        return self::check($scaled, $field);
    }

    /** The shortest text that reads back as the same float, whatever the ini settings say. */
    private static function shortest(float $value): string
    {
        for ($precision = 0; $precision < 17; $precision++) {
            $text = sprintf('%.' . $precision . 'e', $value);
            if ((float) $text === $value) {
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', $text);
        return $mantissa . 'e' . ((int) $exponent < 0 ? '-' : '+') . abs((int) $exponent);
    }

    public static function check(int|float $scaled, string $field): int
    {
        if (!is_int($scaled) || $scaled > self::LIMIT) {
            throw new JofotaraError($field, 'is too large (the limit is 100,000,000)');
        }
        return $scaled;
    }

    public static function multiply(int $a, int $b, string $field): int
    {
        $ah = intdiv($a, self::SCALE);
        $al = $a % self::SCALE;
        $bh = intdiv($b, self::SCALE);
        $bl = $b % self::SCALE;
        if ($ah * $bh > 100_000_000) {
            throw new JofotaraError($field, 'is too large (the limit is 100,000,000)');
        }
        $result = $ah * $bh * self::SCALE + $ah * $bl + $al * $bh + intdiv($al * $bl + intdiv(self::SCALE, 2), self::SCALE);
        return self::check($result, $field);
    }

    /** $rate is a whole percent. */
    public static function percentOf(int $amount, int $rate): int
    {
        return intdiv($amount * $rate + 50, 100);
    }

    /** At least 3 decimals (the dinar has 1000 fils), at most 9. */
    public static function format(int $scaled): string
    {
        $fraction = str_pad((string) ($scaled % self::SCALE), 9, '0', STR_PAD_LEFT);
        $fraction = substr($fraction, 0, max(3, strlen(rtrim($fraction, '0'))));
        return intdiv($scaled, self::SCALE) . '.' . $fraction;
    }
}
