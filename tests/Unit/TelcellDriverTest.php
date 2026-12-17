<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\Telcell\TelcellDriver;
use OonaTools\ArmenianPayments\Drivers\Telcell\TelcellSigner;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;
use PHPUnit\Framework\TestCase;

final class TelcellDriverTest extends TestCase
{
    private const ISSUER = 'shop@example.am';
    private const SHOP_KEY = 'telcell-shop-secret-key';

    private function makeDriver(): TelcellDriver
    {
        return new TelcellDriver([
            'test' => [
                'gateway_url' => TelcellDriver::DEFAULT_GATEWAY_URL,
                'issuer' => self::ISSUER,
                'shop_key' => self::SHOP_KEY,
            ],
            'valid_days' => 2,
        ], 'test');
    }

    public function test_checkout_builds_post_invoice_with_base64_and_md5_security_code(): void
    {
        $driver = $this->makeDriver();

        $res = $driver->checkout(new CheckoutRequest(
            orderId: 88,
            gatewayOrderId: 'INV-88',
            amount: 4500.00,
            currency: 'AMD',
            description: 'Telcell Test Order',
            language: 'hy',
        ));

        $this->assertTrue($res->isFormPost());
        $this->assertSame('PostInvoice', $res->formFields['action']);
        $this->assertSame('֏', $res->formFields['currency']);
        $this->assertSame('4500', $res->formFields['price']);
        $this->assertSame(base64_encode('Telcell Test Order'), $res->formFields['product']);
        $this->assertSame(base64_encode('INV-88'), $res->formFields['issuer_id']);
        $this->assertSame('2', $res->formFields['valid_days']);

        $expectedCode = TelcellSigner::computeRequestCode(
            self::SHOP_KEY,
            self::ISSUER,
            '֏',
            '4500',
            base64_encode('Telcell Test Order'),
            base64_encode('INV-88'),
            '2',
        );
        $this->assertSame($expectedCode, $res->formFields['security_code']);
    }

    public function test_callback_verifies_checksum_and_requires_numeric_sum_and_valid_currency(): void
    {
        $driver = $this->makeDriver();

        $base = [
            'invoice' => 'TC-999',
            'issuer_id' => 'INV-88',
            'payment_id' => 'PMT-123',
            'currency' => '֏',
            'sum' => '4500',
            'time' => '2026-12-17 12:30:00',
            'status' => 'PAID',
        ];
        $base['checksum'] = TelcellSigner::computeCallbackChecksum(
            self::SHOP_KEY,
            $base['invoice'],
            $base['issuer_id'],
            $base['payment_id'],
            $base['currency'],
            $base['sum'],
            $base['time'],
            $base['status'],
        );

        $paid = $driver->handleCallback($base);
        $this->assertTrue($paid->verified);
        $this->assertSame(TransactionStatus::Completed, $paid->status);
        $this->assertSame(4500.0, $paid->amount);
        $this->assertSame('AMD', $paid->currency);

        // Missing/non-numeric sum on PAID must fail closed!
        $badSum = $base;
        $badSum['sum'] = 'not-a-number';
        $badSum['checksum'] = TelcellSigner::computeCallbackChecksum(
            self::SHOP_KEY,
            $badSum['invoice'],
            $badSum['issuer_id'],
            $badSum['payment_id'],
            $badSum['currency'],
            $badSum['sum'],
            $badSum['time'],
            $badSum['status'],
        );
        $this->assertFalse($driver->handleCallback($badSum)->verified);

        // Unknown currency on PAID must fail closed!
        $badCur = $base;
        $badCur['currency'] = 'ZZZ';
        $badCur['checksum'] = TelcellSigner::computeCallbackChecksum(
            self::SHOP_KEY,
            $badCur['invoice'],
            $badCur['issuer_id'],
            $badCur['payment_id'],
            $badCur['currency'],
            $badCur['sum'],
            $badCur['time'],
            $badCur['status'],
        );
        $this->assertFalse($driver->handleCallback($badCur)->verified);

        // Browser return without checksum -> Pending (unverified).
        $ret = $driver->handleCallback(['issuer_id' => 'INV-88'], 'return');
        $this->assertFalse($ret->verified);
        $this->assertSame(TransactionStatus::Pending, $ret->status);

        $ref = new TransactionReference(gatewayOrderId: 'INV-88');
        $this->assertSame(TransactionStatus::Unsupported, $driver->capture($ref, 4500.0)->status);
        $this->assertSame(TransactionStatus::Unsupported, $driver->refund($ref, 4500.0)->status);
    }

    public function test_signer_rejects_empty_shop_key(): void
    {
        $this->assertFalse(TelcellSigner::verifyCallbackChecksum(['checksum' => md5('a')], ''));

        $this->expectException(InvalidSignatureException::class);
        TelcellSigner::computeRequestCode('', self::ISSUER, '֏', '100', 'YQ==', 'MQ==', '1');
    }
}
