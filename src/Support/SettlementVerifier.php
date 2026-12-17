<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Support;

use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Exceptions\ArmenianPaymentsException;

/**
 * Verifies that a gateway-verified settlement result matches the expected order amount
 * and currency before fulfilling an order.
 *
 * Security invariant: ALWAYS fails closed when result is unverified, not in a settled
 * payment status (`Completed` / `Authorized`), when amount is null, non-positive,
 * non-finite, exceeds tolerance, or when either currency is unknown/mismatched.
 */
final class SettlementVerifier
{
    public const DEFAULT_TOLERANCE = 0.01;

    public static function verify(
        TransactionResult $result,
        float $expectedAmount,
        string $expectedCurrency,
        float $tolerance = self::DEFAULT_TOLERANCE,
    ): bool {
        return self::failureReason($result, $expectedAmount, $expectedCurrency, $tolerance) === null;
    }

    public static function assertValid(
        TransactionResult $result,
        float $expectedAmount,
        string $expectedCurrency,
        float $tolerance = self::DEFAULT_TOLERANCE,
    ): void {
        $reason = self::failureReason($result, $expectedAmount, $expectedCurrency, $tolerance);
        if ($reason !== null) {
            throw new ArmenianPaymentsException($reason);
        }
    }

    public static function failureReason(
        TransactionResult $result,
        float $expectedAmount,
        string $expectedCurrency,
        float $tolerance = self::DEFAULT_TOLERANCE,
    ): ?string {
        if (! $result->verified) {
            return 'Transaction result is not cryptographically or server-verified.';
        }

        if (! $result->status->isSettlement()) {
            return sprintf(
                'Transaction status "%s" is not a settled payment status.',
                $result->status->value,
            );
        }

        if ($result->amount === null) {
            return 'Transaction result is missing a settled amount (fail closed).';
        }

        if (! is_finite($result->amount) || ! is_finite($expectedAmount)) {
            return 'Transaction amount is not a finite number.';
        }

        if ($result->amount <= 0 || $expectedAmount <= 0) {
            return 'Transaction amount must be greater than zero.';
        }

        if ($tolerance < 0 || ! is_finite($tolerance)) {
            return 'Settlement tolerance must be a non-negative finite number.';
        }

        if (round(abs($result->amount - $expectedAmount), 6) > round($tolerance, 6)) {
            return sprintf(
                'Settled amount %.2f does not match expected amount %.2f (tolerance %.2f).',
                $result->amount,
                $expectedAmount,
                $tolerance,
            );
        }

        $normalizedExpected = Currency::normalize($expectedCurrency);
        if ($normalizedExpected === null) {
            return sprintf('Expected currency "%s" is unknown or unsupported.', $expectedCurrency);
        }

        if ($result->currency === null || $result->currency === '') {
            return 'Transaction result is missing a currency code (fail closed).';
        }

        $normalizedActual = Currency::normalize($result->currency);
        if ($normalizedActual === null) {
            return sprintf('Settled currency "%s" is unknown or unsupported.', $result->currency);
        }

        if ($normalizedActual !== $normalizedExpected) {
            return sprintf(
                'Settled currency "%s" does not match expected currency "%s".',
                $normalizedActual,
                $normalizedExpected,
            );
        }

        return null;
    }
}
