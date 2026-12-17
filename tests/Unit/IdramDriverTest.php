<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\Idram\IdramDriver;
use OonaTools\ArmenianPayments\Drivers\Idram\IdramSigner;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;
use PHPUnit\Framework\TestCase;

final class IdramDriverTest extends TestCase
{
    private const REC_ACCOUNT = '100000114';
    private const SECRET_KEY = 'idram-super-secret';

    private function makeDriver(bool $configured = true): IdramDriver
    {
        return new IdramDriver([
            'test' => [
                'gateway_url' => IdramDriver::DEFAULT_GATEWAY_URL,
                'rec_account' => $configured ? self::REC_ACCOUNT : '',
                'secret_key' => $configured ? self::SECRET_KEY : '',
                'email' => 'billing@shop.am',
            ],
        ], 'test');
    }

    public function test_checkout_generates_utf8_form_post_and_enforces_amd(): void
    {
        $driver = $this->makeDriver();

        $res = $driver->checkout(new CheckoutRequest(
            orderId: 77,
            gatewayOrderId: 'BILL-77',
            amount: 3500.00,
            currency: 'AMD',
            description: 'Պատվեր #77',
            language: 'hy',
        ));

        $this->assertTrue($res->isFormPost());
        $this->assertSame(IdramDriver::DEFAULT_GATEWAY_URL, $res->formAction);
        $this->assertSame('AM', $res->formFields['EDP_LANGUAGE']);
        $this->assertSame(self::REC_ACCOUNT, $res->formFields['EDP_REC_ACCOUNT']);
        $this->assertSame('3500.00', $res->formFields['EDP_AMOUNT']);
        $this->assertSame('BILL-77', $res->formFields['EDP_BILL_NO']);
        $this->assertSame('billing@shop.am', $res->formFields['EDP_EMAIL']);

        $usd = $driver->checkout(new CheckoutRequest(orderId: 78, amount: 10, currency: 'USD'));
        $this->assertFalse($usd->success);
        $this->assertSame('unsupported_currency', $usd->errorCode);
    }

    public function test_precheck_confirmation_and_security_guards(): void
    {
        $driver = $this->makeDriver();

        // Unconfigured driver MUST reject callbacks.
        $unconfigured = $this->makeDriver(configured: false);
        $this->assertFalse($unconfigured->handleCallback(['EDP_PRECHECK' => 'YES'])->verified);

        // Browser return is unsigned -> never settles.
        $browserReturn = $driver->handleCallback(['EDP_BILL_NO' => 'BILL-77'], 'return');
        $this->assertFalse($browserReturn->verified);
        $this->assertSame(TransactionStatus::Pending, $browserReturn->status);

        // Step (a) EDP_PRECHECK
        $precheck = $driver->handleCallback([
            'EDP_PRECHECK' => 'YES',
            'EDP_BILL_NO' => 'BILL-77',
            'EDP_REC_ACCOUNT' => self::REC_ACCOUNT,
            'EDP_AMOUNT' => '3500.00',
        ], 'callback');
        $this->assertTrue($precheck->verified);
        $this->assertSame(TransactionStatus::PrecheckOk, $precheck->status);
        $this->assertSame('OK', $precheck->httpReply);

        // Step (b) Confirmation with valid MD5 EDP_CHECKSUM
        $checksum = IdramSigner::computeChecksum(
            self::REC_ACCOUNT,
            '3500.00',
            self::SECRET_KEY,
            'BILL-77',
            '200000999',
            '20261217000001',
            '17/12/2026',
        );

        $confirmed = $driver->handleCallback([
            'EDP_BILL_NO' => 'BILL-77',
            'EDP_REC_ACCOUNT' => self::REC_ACCOUNT,
            'EDP_PAYER_ACCOUNT' => '200000999',
            'EDP_AMOUNT' => '3500.00',
            'EDP_TRANS_ID' => '20261217000001',
            'EDP_TRANS_DATE' => '17/12/2026',
            'EDP_CHECKSUM' => $checksum,
        ], 'callback');

        $this->assertTrue($confirmed->verified);
        $this->assertSame(TransactionStatus::Completed, $confirmed->status);
        $this->assertSame(3500.00, $confirmed->amount);
        $this->assertSame('AMD', $confirmed->currency);
        $this->assertSame('OK', $confirmed->httpReply);

        // Tampered checksum rejected.
        $badChecksum = $driver->handleCallback([
            'EDP_BILL_NO' => 'BILL-77',
            'EDP_REC_ACCOUNT' => self::REC_ACCOUNT,
            'EDP_PAYER_ACCOUNT' => '200000999',
            'EDP_AMOUNT' => '3500.00',
            'EDP_TRANS_ID' => '20261217000001',
            'EDP_TRANS_DATE' => '17/12/2026',
            'EDP_CHECKSUM' => str_repeat('F', 32),
        ], 'callback');
        $this->assertFalse($badChecksum->verified);

        $ref = new TransactionReference(gatewayOrderId: 'BILL-77');
        $this->assertSame(TransactionStatus::Unsupported, $driver->capture($ref, 3500.0)->status);
        $this->assertSame(TransactionStatus::Unsupported, $driver->refund($ref, 3500.0)->status);
        $this->assertSame(TransactionStatus::Unsupported, $driver->fetchStatus($ref)->status);
    }

    public function test_signer_rejects_empty_secret(): void
    {
        $this->assertFalse(IdramSigner::verifyChecksum(['EDP_CHECKSUM' => md5('x')], self::REC_ACCOUNT, ''));

        $this->expectException(InvalidSignatureException::class);
        IdramSigner::computeChecksum(self::REC_ACCOUNT, '100.00', '', '1', '2', '3', '17/12/2026');
    }
}
