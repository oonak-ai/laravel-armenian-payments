<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Support\PayloadRedactor;
use PHPUnit\Framework\TestCase;

final class PayloadRedactorTest extends TestCase
{
    public function test_recursively_redacts_secrets_tokens_and_card_pii(): void
    {
        $payload = [
            'ORDER' => '000123',
            'AMOUNT' => '15000.00',
            'CURRENCY' => 'AMD',
            'Password' => 'my-secret-pass',
            'secret_key' => '0123456789abcdef',
            'P_SIGN' => 'AABBCCDD11223344',
            'ClientID' => 'uuid-client-123',
            'Opaque' => '100:200:abcdef1234567890',
            'M_INFO' => 'eyJicm93c2VySVAiOiIxLjIuMy40In0=',
            'Authorization' => 'Bearer live-token-999',
            'headers' => [
                'X-Custom' => 'Bearer leaked-header-value',
                'bearer_token' => 'secret-bearer',
            ],
            'cardAuthInfo' => [
                'pan' => '411111******1111',
                'cardholderName' => 'JOHN DOE',
                'approvalCode' => '123456',
            ],
        ];

        $redacted = PayloadRedactor::redact($payload);

        $this->assertSame('000123', $redacted['ORDER']);
        $this->assertSame('15000.00', $redacted['AMOUNT']);
        $this->assertSame('AMD', $redacted['CURRENCY']);
        $this->assertSame('123456', $redacted['cardAuthInfo']['approvalCode']);

        $this->assertSame(PayloadRedactor::REDACTED, $redacted['Password']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['secret_key']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['P_SIGN']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['ClientID']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['Opaque']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['M_INFO']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['Authorization']);
        $this->assertSame('Bearer ' . PayloadRedactor::REDACTED, $redacted['headers']['X-Custom']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['headers']['bearer_token']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['cardAuthInfo']['pan']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['cardAuthInfo']['cardholderName']);
    }

    public function test_redacts_extended_sensitive_keys_mid_string_auth_and_query_params(): void
    {
        $payload = [
            'expiration' => '202912',
            'card_expiry' => '12/29',
            'userName' => 'merchant_live_user',
            'api_key' => 'ak_live_123',
            'apiKey' => 'ak_live_456',
            'phone' => '+37491000000',
            'error_log' => 'Gateway failed with Authorization: Bearer super-secret-jwt and Basic dXNlcjpwYXNz while calling endpoint',
            'return_url' => 'https://shop.am/return?ap_order=123&ap_sig=deadbeef1234&p_sign=AABBCC&password=pw1&secret=s1&token=t1&checksum=c1&opaque=o1#done',
        ];

        $redacted = PayloadRedactor::redact($payload);

        $this->assertSame(PayloadRedactor::REDACTED, $redacted['expiration']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['card_expiry']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['userName']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['api_key']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['apiKey']);
        $this->assertSame(PayloadRedactor::REDACTED, $redacted['phone']);

        $this->assertStringNotContainsString('super-secret-jwt', $redacted['error_log']);
        $this->assertStringNotContainsString('dXNlcjpwYXNz', $redacted['error_log']);
        $this->assertStringContainsString('Bearer ' . PayloadRedactor::REDACTED, $redacted['error_log']);
        $this->assertStringContainsString('Basic ' . PayloadRedactor::REDACTED, $redacted['error_log']);

        $url = $redacted['return_url'];
        $this->assertStringContainsString('ap_order=123', $url);
        $this->assertStringContainsString('ap_sig=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringContainsString('p_sign=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringContainsString('password=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringContainsString('secret=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringContainsString('token=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringContainsString('checksum=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringContainsString('opaque=' . PayloadRedactor::REDACTED, $url);
        $this->assertStringEndsWith('#done', $url);
    }
}
