<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Exceptions\ArmenianPaymentsException;
use OonaTools\ArmenianPayments\Support\SettlementVerifier;
use PHPUnit\Framework\TestCase;

final class SettlementVerifierTest extends TestCase
{
    public function test_accepts_matching_verified_settlement_within_tolerance(): void
    {
        $result = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: 15000.00,
            currency: 'AMD',
        );

        $this->assertTrue(SettlementVerifier::verify($result, 15000.00, 'AMD'));
        $this->assertTrue(SettlementVerifier::verify($result, 15000.01, 'amd'));
        SettlementVerifier::assertValid($result, 15000.00, '051');
    }

    public function test_fails_closed_when_amount_is_null(): void
    {
        $result = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: null,
            currency: 'AMD',
        );

        $this->assertFalse(SettlementVerifier::verify($result, 15000.00, 'AMD'));
        $this->assertStringContainsString('missing', (string) SettlementVerifier::failureReason($result, 15000.00, 'AMD'));
    }

    public function test_rejects_amount_mismatch_beyond_tolerance(): void
    {
        $result = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: 14999.90,
            currency: 'AMD',
        );

        $this->assertFalse(SettlementVerifier::verify($result, 15000.00, 'AMD'));
    }

    public function test_rejects_currency_mismatch_or_unknown_currency(): void
    {
        $usdResult = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: 100.00,
            currency: 'USD',
        );
        $this->assertFalse(SettlementVerifier::verify($usdResult, 100.00, 'AMD'));

        $unknownResult = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: 100.00,
            currency: 'XYZ',
        );
        $this->assertFalse(SettlementVerifier::verify($unknownResult, 100.00, 'XYZ'));

        $nullCurrencyResult = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: 100.00,
            currency: null,
        );
        $this->assertFalse(SettlementVerifier::verify($nullCurrencyResult, 100.00, 'AMD'));
    }

    public function test_rejects_unverified_result_and_throws_on_assert(): void
    {
        $result = new TransactionResult(
            verified: false,
            status: TransactionStatus::Completed,
            amount: 5000.00,
            currency: 'AMD',
        );

        $this->assertFalse(SettlementVerifier::verify($result, 5000.00, 'AMD'));

        $this->expectException(ArmenianPaymentsException::class);
        SettlementVerifier::assertValid($result, 5000.00, 'AMD');
    }

    public function test_rejects_non_settlement_statuses_even_when_verified(): void
    {
        $nonSettlementStatuses = [
            TransactionStatus::PrecheckOk,
            TransactionStatus::Failed,
            TransactionStatus::Cancelled,
            TransactionStatus::Pending,
            TransactionStatus::Refunded,
            TransactionStatus::PartiallyRefunded,
            TransactionStatus::Unsupported,
        ];

        foreach ($nonSettlementStatuses as $status) {
            $result = new TransactionResult(
                verified: true,
                status: $status,
                amount: 5000.00,
                currency: 'AMD',
            );

            $this->assertFalse(
                SettlementVerifier::verify($result, 5000.00, 'AMD'),
                sprintf('Status "%s" must NEVER pass settlement verification.', $status->value),
            );
            $this->assertStringContainsString(
                'not a settled payment status',
                (string) SettlementVerifier::failureReason($result, 5000.00, 'AMD'),
            );
        }

        // Authorized pre-auth is a valid settlement status.
        $authorized = new TransactionResult(
            verified: true,
            status: TransactionStatus::Authorized,
            amount: 5000.00,
            currency: 'AMD',
        );
        $this->assertTrue(SettlementVerifier::verify($authorized, 5000.00, 'AMD'));
    }

    public function test_rejects_non_finite_expected_or_settled_amounts(): void
    {
        $validResult = new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            amount: 5000.00,
            currency: 'AMD',
        );

        foreach ([NAN, INF, -INF] as $nonFinite) {
            $this->assertFalse(SettlementVerifier::verify($validResult, $nonFinite, 'AMD'));
            $this->assertStringContainsString(
                'finite',
                (string) SettlementVerifier::failureReason($validResult, $nonFinite, 'AMD'),
            );

            $badResult = new TransactionResult(
                verified: true,
                status: TransactionStatus::Completed,
                amount: $nonFinite,
                currency: 'AMD',
            );
            $this->assertFalse(SettlementVerifier::verify($badResult, 5000.00, 'AMD'));
        }
    }
}
