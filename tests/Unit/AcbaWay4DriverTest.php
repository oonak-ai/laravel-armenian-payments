<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\AcbaWay4\AcbaWay4Driver;
use OonaTools\ArmenianPayments\Drivers\AcbaWay4\AcbaWay4Signer;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;
use PHPUnit\Framework\TestCase;

final class AcbaWay4DriverTest extends TestCase
{
    private const SECRET_HEX = '00112233445566778899AABBCCDDEEFF';

    /**
     * @param array<string, mixed> $overrides
     */
    private function makeDriver(array $overrides = [], ?HttpFactory $http = null): AcbaWay4Driver
    {
        $config = array_replace_recursive([
            'test' => [
                'gateway_url' => AcbaWay4Driver::DEFAULT_TEST_URL,
                'merchant_id' => '000000000000001',
                'terminal_id' => '12345678',
                'secret_key' => self::SECRET_HEX,
            ],
            'mac_algorithm' => 'sha1',
            'secret_key_format' => 'auto',
            'transaction_mode' => 'sale',
            'merchant_name' => 'Oonak Shop',
            'merchant_url' => 'https://shop.am',
            'country_code' => 'AM',
            'merch_gmt' => '+4',
            'send_m_info' => true,
        ], $overrides);

        return new AcbaWay4Driver($config, 'test', 30, $http);
    }

    public function test_signer_rejects_empty_secret_key_and_supports_sha1_sha256_sha512(): void
    {
        $fields = ['ORDER' => '000042', 'AMOUNT' => '1500.00'];
        $order = ['ORDER', 'AMOUNT', 'MISSING'];

        $this->assertSame('600004271500.00-', AcbaWay4Signer::buildMacSource($fields, $order));

        foreach (['sha1', 'sha256', 'sha512'] as $algo) {
            $sig = AcbaWay4Signer::signFields($fields, $order, self::SECRET_HEX, $algo, 'auto');
            $this->assertTrue(AcbaWay4Signer::verifyFields($fields, $order, $sig, self::SECRET_HEX, $algo, 'auto'));
            $this->assertFalse(AcbaWay4Signer::verifyFields($fields, $order, $sig, '', $algo, 'auto'));
        }

        $this->expectException(InvalidSignatureException::class);
        AcbaWay4Signer::signFields($fields, $order, '   ', 'sha256');
    }

    public function test_checkout_builds_signed_form_post_with_m_info_and_html_form(): void
    {
        $driver = $this->makeDriver(['mac_algorithm' => 'sha256']);

        $response = $driver->checkout(new CheckoutRequest(
            orderId: 42,
            amount: 15000.00,
            currency: 'AMD',
            description: 'Order #42',
            returnUrl: 'https://shop.am/return',
            language: 'hy',
            extra: [
                'browserIP' => '203.0.113.10',
                'browserLanguage' => 'hy-AM',
                'ignoredKey' => 'should-not-appear',
            ],
        ));

        $this->assertTrue($response->isFormPost());
        $this->assertSame('000042', $response->gatewayOrderId);
        $this->assertSame('1', $response->trtype);
        $this->assertSame('15000.00', $response->formFields['AMOUNT']);
        $this->assertSame('AMD', $response->formFields['CURRENCY']);
        $this->assertSame('hy', $response->formFields['LANG']);
        $this->assertArrayHasKey('P_SIGN', $response->formFields);
        $this->assertArrayHasKey('M_INFO', $response->formFields);

        $decodedMInfo = json_decode((string) base64_decode($response->formFields['M_INFO'], true), true);
        $this->assertSame(['browserLanguage' => 'hy-AM', 'browserIP' => '203.0.113.10'], $decodedMInfo);

        $this->assertTrue(AcbaWay4Signer::verifyFields(
            $response->formFields,
            AcbaWay4Signer::AUTH_REQUEST_FIELDS,
            $response->formFields['P_SIGN'],
            self::SECRET_HEX,
            'sha256',
            'auto',
        ));

        $html = $response->toHtmlForm(autoSubmit: true);
        $this->assertStringContainsString('accept-charset="UTF-8"', $html);
        $this->assertStringContainsString('name="P_SIGN"', $html);
    }

    public function test_checkout_preauth_sets_trtype_zero_and_rejects_unknown_currency(): void
    {
        $driver = $this->makeDriver(['transaction_mode' => 'preauth']);

        $preauth = $driver->checkout(new CheckoutRequest(
            orderId: 100001,
            amount: 5000,
            currency: 'USD',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertTrue($preauth->success);
        $this->assertSame('0', $preauth->formFields['TRTYPE']);

        $badCurrency = $driver->checkout(new CheckoutRequest(
            orderId: 100002,
            amount: 5000,
            currency: 'XYZ',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertFalse($badCurrency->success);
        $this->assertSame('UNSUPPORTED_CURRENCY', $badCurrency->errorCode);
    }

    public function test_handle_callback_verifies_terminal_order_and_signature(): void
    {
        $driver = $this->makeDriver();
        $payload = [
            'TERMINAL' => '12345678',
            'TRTYPE' => '1',
            'ORDER' => '000042',
            'AMOUNT' => '15000.00',
            'CURRENCY' => 'AMD',
            'ACTION' => '0',
            'RC' => '00',
            'APPROVAL' => '123456',
            'RRN' => '998877665544',
            'INT_REF' => 'ABCDEF123456',
            'TIMESTAMP' => '20261217120000',
            'NONCE' => 'AABBCCDD11223344',
        ];
        $payload['P_SIGN'] = AcbaWay4Signer::signFields($payload, AcbaWay4Signer::RESPONSE_FIELDS, self::SECRET_HEX);

        $ok = $driver->handleCallback($payload);
        $this->assertTrue($ok->verified);
        $this->assertSame(TransactionStatus::Completed, $ok->status);
        $this->assertSame(15000.00, $ok->amount);
        $this->assertSame('AMD', $ok->currency);

        // Wrong TERMINAL must fail closed even if P_SIGN matches the tampered terminal.
        $wrongTerminal = $payload;
        $wrongTerminal['TERMINAL'] = '99999999';
        $wrongTerminal['P_SIGN'] = AcbaWay4Signer::signFields($wrongTerminal, AcbaWay4Signer::RESPONSE_FIELDS, self::SECRET_HEX);
        $rejectedTerminal = $driver->handleCallback($wrongTerminal);
        $this->assertFalse($rejectedTerminal->verified);
        $this->assertSame(400, $rejectedTerminal->httpStatus);

        // Invalid P_SIGN must fail closed.
        $badSign = $payload;
        $badSign['P_SIGN'] = str_repeat('0', 40);
        $rejectedSign = $driver->handleCallback($badSign);
        $this->assertFalse($rejectedSign->verified);
    }

    public function test_capture_and_refund_enforce_tls_and_verify_backoffice_response_signature_terminal_and_order(): void
    {
        $http = new HttpFactory();

        $callIndex = 0;
        $http->fake(function (Request $request) use ($http, &$callIndex) {
            $callIndex++;
            $reqData = $request->data();
            $nonce = (string) ($reqData['NONCE'] ?? '');

            $fields = [
                'TERMINAL' => '12345678',
                'TRTYPE' => $callIndex === 2 ? '24' : '21',
                'ORDER' => $callIndex === 3 ? '999999' : '000042',
                'AMOUNT' => '15000.00',
                'CURRENCY' => 'AMD',
                'ACTION' => '0',
                'RC' => '00',
                'APPROVAL' => '654321',
                'RRN' => '998877665544',
                'INT_REF' => 'ABCDEF123456',
                'TIMESTAMP' => '20261217120500',
                'NONCE' => $nonce,
            ];
            $fields['P_SIGN'] = AcbaWay4Signer::signFields($fields, AcbaWay4Signer::RESPONSE_FIELDS, self::SECRET_HEX);

            if ($callIndex === 2) {
                $html = '';
                foreach ($fields as $k => $v) {
                    $html .= sprintf('<input name="%s" value="%s">', $k, $v);
                }

                return $http->response($html, 200);
            }

            return $http->response(http_build_query($fields), 200);
        });

        $driver = $this->makeDriver([], $http);
        $ref = new TransactionReference(
            gatewayOrderId: '000042',
            intRef: 'ABCDEF123456',
            rrn: '998877665544',
            amount: 15000.00,
            currency: 'AMD',
        );

        $capture = $driver->capture($ref, 15000.00);
        $this->assertTrue($capture->verified);
        $this->assertSame(TransactionStatus::Completed, $capture->status);

        $refund = $driver->refund($ref, 15000.00);
        $this->assertTrue($refund->verified);
        $this->assertSame(TransactionStatus::Refunded, $refund->status);

        // ORDER mismatch in backoffice response must fail closed.
        $mismatch = $driver->capture($ref, 15000.00);
        $this->assertFalse($mismatch->verified);
        $this->assertSame(TransactionStatus::Failed, $mismatch->status);

        // Fetch status is unsupported on WAY4 CGI.
        $this->assertSame(TransactionStatus::Unsupported, $driver->fetchStatus($ref)->status);

        $http->assertSent(function (Request $request): bool {
            return $request->url() === AcbaWay4Driver::DEFAULT_TEST_URL;
        });
    }

    public function test_backoffice_rejects_trtype_and_nonce_mismatches(): void
    {
        $http = new HttpFactory();

        $callIndex = 0;
        $http->fake(function (Request $request) use ($http, &$callIndex) {
            $callIndex++;
            $reqData = $request->data();
            $nonce = (string) ($reqData['NONCE'] ?? '');

            $fields = [
                'TERMINAL' => '12345678',
                'TRTYPE' => match ($callIndex) {
                    1 => '24', // Mismatched TRTYPE (capture expects 21)
                    2 => '',   // Missing TRTYPE
                    default => '21',
                },
                'ORDER' => '000042',
                'AMOUNT' => '15000.00',
                'CURRENCY' => 'AMD',
                'ACTION' => '0',
                'RC' => '00',
                'APPROVAL' => '654321',
                'RRN' => '998877665544',
                'INT_REF' => 'ABCDEF123456',
                'TIMESTAMP' => '20261217120500',
                'NONCE' => $callIndex === 3 ? 'DEADBEEFDEADBEEF' : ($callIndex === 4 ? '' : strtolower($nonce)),
            ];
            $fields['P_SIGN'] = AcbaWay4Signer::signFields($fields, AcbaWay4Signer::RESPONSE_FIELDS, self::SECRET_HEX);

            return $http->response(http_build_query($fields), 200);
        });

        $driver = $this->makeDriver([], $http);
        $ref = new TransactionReference(
            gatewayOrderId: '000042',
            intRef: 'ABCDEF123456',
            rrn: '998877665544',
            amount: 15000.00,
            currency: 'AMD',
        );

        // 1. Mismatched TRTYPE fails closed.
        $badTrtype = $driver->capture($ref, 15000.00);
        $this->assertFalse($badTrtype->verified);
        $this->assertStringContainsString('TRTYPE', $badTrtype->message);

        // 2. Missing TRTYPE fails closed.
        $missingTrtype = $driver->capture($ref, 15000.00);
        $this->assertFalse($missingTrtype->verified);
        $this->assertStringContainsString('TRTYPE', $missingTrtype->message);

        // 3. Mismatched NONCE fails closed.
        $badNonce = $driver->capture($ref, 15000.00);
        $this->assertFalse($badNonce->verified);
        $this->assertStringContainsString('NONCE', $badNonce->message);

        // 4. Omitted NONCE MUST fail closed.
        $noNonce = $driver->capture($ref, 15000.00);
        $this->assertFalse($noNonce->verified);
        $this->assertStringContainsString('NONCE', $noNonce->message);

        // 5. Case-insensitive matching NONCE is accepted.
        $lowerNonce = $driver->capture($ref, 15000.00);
        $this->assertTrue($lowerNonce->verified);
    }

    public function test_signer_throws_on_unknown_mac_algorithm(): void
    {
        $this->expectException(InvalidSignatureException::class);
        AcbaWay4Signer::normalizeAlgorithm('md5');
    }

    public function test_rejects_unknown_or_empty_trtype_in_callback_response(): void
    {
        $driver = $this->makeDriver();
        foreach (['', '99', '22'] as $badTrtype) {
            $payload = [
                'TERMINAL' => '12345678',
                'TRTYPE' => $badTrtype,
                'ORDER' => '000042',
                'AMOUNT' => '15000.00',
                'CURRENCY' => 'AMD',
                'ACTION' => '0',
                'RC' => '00',
                'APPROVAL' => '123456',
                'RRN' => '998877665544',
                'INT_REF' => 'ABCDEF123456',
                'TIMESTAMP' => '20261217120000',
                'NONCE' => 'AABBCCDD11223344',
            ];
            $payload['P_SIGN'] = AcbaWay4Signer::signFields($payload, AcbaWay4Signer::RESPONSE_FIELDS, self::SECRET_HEX);

            $res = $driver->handleCallback($payload);
            $this->assertFalse($res->verified);
            $this->assertSame(TransactionStatus::Failed, $res->status);
        }
    }

    public function test_checkout_rejects_oversized_or_non_digit_order_amount_merchant_terminal_and_bad_gateway_url(): void
    {
        $driver = $this->makeDriver();

        // Non-digit ORDER
        $nonDigit = $driver->checkout(new CheckoutRequest(
            orderId: 'ORD-42',
            amount: 1000,
            currency: 'AMD',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertFalse($nonDigit->success);
        $this->assertSame('INVALID_ORDER_ID', $nonDigit->errorCode);

        // Oversized ORDER (>32 digits)
        $longOrder = $driver->checkout(new CheckoutRequest(
            orderId: str_repeat('1', 33),
            amount: 1000,
            currency: 'AMD',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertFalse($longOrder->success);
        $this->assertSame('INVALID_ORDER_ID', $longOrder->errorCode);

        // Oversized AMOUNT (>12 chars)
        $bigAmount = $driver->checkout(new CheckoutRequest(
            orderId: 42,
            amount: 1234567890.50,
            currency: 'AMD',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertFalse($bigAmount->success);
        $this->assertSame('INVALID_AMOUNT', $bigAmount->errorCode);

        // Oversized MERCHANT (>15)
        $badMerch = $this->makeDriver(['test' => ['merchant_id' => str_repeat('1', 16)]])->checkout(new CheckoutRequest(
            orderId: 42,
            amount: 1000,
            currency: 'AMD',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertFalse($badMerch->success);
        $this->assertSame('INVALID_CONFIGURATION', $badMerch->errorCode);

        // Oversized TERMINAL (>8)
        $badTerm = $this->makeDriver(['test' => ['terminal_id' => '123456789']])->checkout(new CheckoutRequest(
            orderId: 42,
            amount: 1000,
            currency: 'AMD',
            returnUrl: 'https://shop.am/return',
        ));
        $this->assertFalse($badTerm->success);
        $this->assertSame('INVALID_CONFIGURATION', $badTerm->errorCode);

        // Invalid gateway_url (non-HTTPS, userinfo, query, backslash, control char)
        foreach ([
            'http://mpi-test.acba.am/cgi',
            'https://user:pass@mpi-test.acba.am/cgi',
            'https://mpi-test.acba.am/cgi?x=1',
            'https://mpi-test.acba.am/cgi#frag',
            'https://mpi-test.acba.am\\cgi',
            "https://mpi-test.acba.am/cgi\n",
        ] as $badUrl) {
            $res = $this->makeDriver(['test' => ['gateway_url' => $badUrl]])->checkout(new CheckoutRequest(
                orderId: 42,
                amount: 1000,
                currency: 'AMD',
                returnUrl: 'https://shop.am/return',
            ));
            $this->assertFalse($res->success, "Expected failure for gateway_url: {$badUrl}");
            $this->assertSame('INVALID_GATEWAY_URL', $res->errorCode);
        }
    }
}
