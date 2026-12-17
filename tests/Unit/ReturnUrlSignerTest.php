<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;
use OonaTools\ArmenianPayments\Support\ReturnUrlSigner;
use PHPUnit\Framework\TestCase;

final class ReturnUrlSignerTest extends TestCase
{
    public function test_signs_and_verifies_return_url_preserving_query_and_fragment(): void
    {
        $signer = new ReturnUrlSigner('base64:' . base64_encode(str_repeat('k', 32)));
        $signed = $signer->sign('https://shop.am/checkout/return?foo=bar#done', 1042, 'acba');

        $this->assertStringContainsString('foo=bar', $signed);
        $this->assertStringEndsWith('#done', $signed);
        $this->assertTrue($signer->verifyUrl($signed, 1042, 'acba'));
    }

    public function test_rejects_tampered_order_driver_or_signature(): void
    {
        $signer = new ReturnUrlSigner('super-secret-app-key');
        $signed = $signer->sign('https://shop.am/return', 'ORD-100', 'ameria');

        // Replay attempt for another order
        $this->assertFalse($signer->verifyUrl($signed, 'ORD-101', 'ameria'));

        // Replay attempt for another driver
        $this->assertFalse($signer->verifyUrl($signed, 'ORD-100', 'ineco'));

        // Tampered signature
        $tampered = $signed . 'ff';
        $this->assertFalse($signer->verifyUrl($tampered, 'ORD-100', 'ameria'));
    }

    public function test_enforces_expiry_timestamp(): void
    {
        $signer = new ReturnUrlSigner('super-secret-app-key');
        $expiresAt = 1_800_000_000;
        $signed = $signer->sign('https://shop.am/return', 'ORD-200', 'idram', $expiresAt);

        $this->assertTrue($signer->verifyUrl($signed, 'ORD-200', 'idram', now: $expiresAt - 10));
        $this->assertFalse($signer->verifyUrl($signed, 'ORD-200', 'idram', now: $expiresAt + 1));
    }

    public function test_fails_closed_with_empty_key(): void
    {
        $signer = new ReturnUrlSigner('');

        $this->assertFalse($signer->verify([
            ReturnUrlSigner::PARAM_ORDER => '1',
            ReturnUrlSigner::PARAM_DRIVER => 'acba',
            ReturnUrlSigner::PARAM_SIGNATURE => str_repeat('a', 64),
        ], '1', 'acba'));

        $this->expectException(InvalidSignatureException::class);
        $signer->sign('https://shop.am/return', '1', 'acba');
    }
}
