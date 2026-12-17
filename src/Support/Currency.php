<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Support;

/**
 * ISO 4217 currency and minor-unit helpers shared across all Armenian payment drivers.
 *
 * Security invariant: unknown currencies ALWAYS fail closed (return null) and
 * are NEVER silently mapped to AMD or any fallback currency.
 */
final class Currency
{
    /**
     * Supported ISO 4217 alpha-3 to numeric-3 currency codes for Armenian gateways.
     *
     * @var array<string, string>
     */
    public const ISO_NUMERIC = [
        'AMD' => '051',
        'USD' => '840',
        'EUR' => '978',
        'RUB' => '643',
    ];

    /**
     * Armenian Dram symbol used by Telcell Wallet WEB v1.
     */
    public const AMD_SYMBOL = '֏';

    /**
     * Currencies treated as zero-decimal when zero-decimal mode is requested
     * (standard ISO minor units for AMD/USD/EUR/RUB are 2 decimals = x100).
     *
     * @var list<string>
     */
    private const ZERO_DECIMAL_CURRENCIES = [
        'JPY',
        'KRW',
        'VND',
    ];

    /**
     * Convert ISO 4217 alpha-3 code to numeric-3 code.
     * Fails closed (returns null) for unknown currencies.
     */
    public static function toNumeric(string $alpha3): ?string
    {
        $code = strtoupper(trim($alpha3));

        return self::ISO_NUMERIC[$code] ?? null;
    }

    /**
     * Convert ISO 4217 numeric-3 code (e.g. '051' or '51') or alpha-3 code to canonical alpha-3.
     * Fails closed (returns null) for unknown currencies.
     */
    public static function toAlpha(string $code): ?string
    {
        $trimmed = trim($code);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed === self::AMD_SYMBOL) {
            return 'AMD';
        }

        $upper = strtoupper($trimmed);
        if (isset(self::ISO_NUMERIC[$upper])) {
            return $upper;
        }

        if (ctype_digit($trimmed)) {
            $padded = str_pad($trimmed, 3, '0', STR_PAD_LEFT);
            $flipped = array_flip(self::ISO_NUMERIC);

            return $flipped[$padded] ?? null;
        }

        return null;
    }

    /**
     * Alias for toAlpha() that normalizes alpha-3, numeric-3, or Dram symbol.
     * Fails closed (returns null) on unknown values.
     */
    public static function normalize(string $currency): ?string
    {
        return self::toAlpha($currency);
    }

    /**
     * Return decimal precision (0 or 2) for a known currency, or null if unknown.
     */
    public static function decimals(string $currency, bool $zeroDecimal = false): ?int
    {
        $alpha = self::normalize($currency);
        if ($alpha === null) {
            return null;
        }

        if ($zeroDecimal || in_array($alpha, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }

        return 2;
    }

    /**
     * Convert major units to minor units (e.g. 1500.50 -> 150050 for 2-decimal, or 1501 for zero-decimal).
     * Fails closed (returns null) for unknown currencies.
     */
    public static function toMinorUnits(float|int|string $amount, string $currency = 'AMD', bool $zeroDecimal = false): ?int
    {
        $decimals = self::decimals($currency, $zeroDecimal);
        if ($decimals === null) {
            return null;
        }

        $multiplier = $decimals === 0 ? 1 : (10 ** $decimals);

        return (int) round(((float) $amount) * $multiplier);
    }

    /**
     * Convert minor units back to major units.
     * Fails closed (returns null) for unknown currencies.
     */
    public static function fromMinorUnits(int|float|string $minorAmount, string $currency = 'AMD', bool $zeroDecimal = false): ?float
    {
        $decimals = self::decimals($currency, $zeroDecimal);
        if ($decimals === null) {
            return null;
        }

        if ($decimals === 0) {
            return round((float) $minorAmount, 0);
        }

        return round(((float) $minorAmount) / (10 ** $decimals), $decimals);
    }

    /**
     * Format major-unit amount with dot decimal separator and no thousands grouping.
     */
    public static function formatDecimal(float|int|string $amount, int $decimals = 2): string
    {
        return number_format((float) $amount, max(0, $decimals), '.', '');
    }

    /**
     * Check whether a currency is known and present in a driver's supported list.
     *
     * @param list<string> $supported
     */
    public static function isSupported(string $currency, array $supported): bool
    {
        $alpha = self::normalize($currency);
        if ($alpha === null) {
            return false;
        }

        $normalizedSupported = array_map('strtoupper', $supported);

        return in_array($alpha, $normalizedSupported, true);
    }
}
