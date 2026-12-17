<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use InvalidArgumentException;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\AcbaWay4\AcbaWay4Driver;
use OonaTools\ArmenianPayments\Drivers\AmeriaVpos\AmeriaVposDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\AraratBankDriver;
use OonaTools\ArmenianPayments\Drivers\Idram\IdramDriver;
use OonaTools\ArmenianPayments\Drivers\Ineco\InecoDriver;
use OonaTools\ArmenianPayments\Drivers\Telcell\TelcellDriver;
use PHPUnit\Framework\TestCase;

final class CheckoutRequestTest extends TestCase
{
    public function test_checkout_request_rejects_non_finite_amounts(): void
    {
        foreach ([NAN, INF, -INF] as $badAmount) {
            try {
                new CheckoutRequest(orderId: 1, amount: $badAmount);
                $this->fail('Expected InvalidArgumentException for non-finite CheckoutRequest amount.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Overflowing numeric string casts to INF and must also be rejected.
        $this->expectException(InvalidArgumentException::class);
        CheckoutRequest::fromArray(['order_id' => 1, 'amount' => '1e309']);
    }

    public function test_transaction_reference_rejects_non_finite_amounts(): void
    {
        foreach ([NAN, INF, -INF] as $badAmount) {
            try {
                new TransactionReference(gatewayOrderId: '1', amount: $badAmount);
                $this->fail('Expected InvalidArgumentException for non-finite TransactionReference amount.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_drivers_reject_non_finite_amounts_on_capture_refund_and_callback_overflow(): void
    {
        $ref = new TransactionReference(
            gatewayOrderId: '000042',
            intRef: 'INT-1',
            rrn: 'RRN-1',
            amount: 1000.00,
            currency: 'AMD',
        );

        $drivers = [
            new AmeriaVposDriver(['test' => ['client_id' => 'c', 'username' => 'u', 'password' => 'p']]),
            new InecoDriver(['test' => ['username' => 'u', 'password' => 'p']]),
            new AraratBankDriver(['test' => ['username' => 'u', 'password' => 'p']]),
            new AcbaWay4Driver(['test' => ['merchant_id' => 'm', 'terminal_id' => '12345678', 'secret_key' => '00112233445566778899AABBCCDDEEFF']]),
        ];

        foreach ($drivers as $driver) {
            foreach ([NAN, INF, -INF] as $badAmount) {
                $this->assertFalse($driver->capture($ref, $badAmount)->verified);
                $this->assertFalse($driver->refund($ref, $badAmount)->verified);
            }
        }

        // Overflowing numeric string '1e309' in Idram precheck must fail closed.
        $idram = new IdramDriver(['test' => ['rec_account' => '100000114', 'secret_key' => 'secret']]);
        $precheck = $idram->handleCallback([
            'EDP_PRECHECK' => 'YES',
            'EDP_BILL_NO' => 'ORD-1',
            'EDP_REC_ACCOUNT' => '100000114',
            'EDP_AMOUNT' => '1e309',
        ]);
        $this->assertFalse($precheck->verified);

        // Overflowing numeric string '1e309' in Telcell PAID callback must fail closed.
        $telcell = new TelcellDriver(['test' => ['issuer' => 'shop', 'shop_key' => 'key']]);
        $checksum = md5('key' . 'INV1' . 'shop' . 'PAY1' . 'AMD' . '1e309' . '2026-12-17' . 'ORD-1' . 'PAID');
        $telcellRes = $telcell->handleCallback([
            'invoice' => 'INV1',
            'issuer_id' => 'ORD-1',
            'payment_id' => 'PAY1',
            'currency' => 'AMD',
            'sum' => '1e309',
            'time' => '2026-12-17',
            'status' => 'PAID',
            'checksum' => $checksum,
        ]);
        $this->assertFalse($telcellRes->verified);
    }
}
