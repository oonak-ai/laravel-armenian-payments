<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\AmeriaVpos\AmeriaVposDriver;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use PHPUnit\Framework\TestCase;

final class AmeriaVposDriverTest extends TestCase
{
    private function makeDriver(?HttpFactory $http = null): AmeriaVposDriver
    {
        return new AmeriaVposDriver([
            'test' => [
                'base_url' => AmeriaVposDriver::DEFAULT_TEST_BASE_URL,
                'client_id' => 'client-uuid-123',
                'username' => 'merchant_user',
                'password' => 'merchant_secret_pw',
                'order_id_offset' => 2800000,
            ],
            'session_timeout' => 1200,
        ], 'test', 30, $http);
    }

    public function test_checkout_utf8_description_and_opaque_binding(): void
    {
        $http = new HttpFactory();
        $http->fake([
            AmeriaVposDriver::DEFAULT_TEST_BASE_URL . '/api/VPOS/InitPayment' => $http->response([
                'ResponseCode' => 1,
                'PaymentID' => 'PAY-UUID-777',
                'ResponseMessage' => 'OK',
            ], 200),
        ]);

        $driver = $this->makeDriver($http);
        $armenianDesc = str_repeat('Հայերեն պատվեր ', 30); // > 250 UTF-8 chars

        $response = $driver->checkout(new CheckoutRequest(
            orderId: 55,
            amount: 12500.50,
            currency: 'AMD',
            description: $armenianDesc,
            returnUrl: 'https://shop.am/return',
            language: 'hy',
        ));

        $this->assertTrue($response->isRedirect());
        $this->assertSame('PAY-UUID-777', $response->intRef);
        $this->assertStringContainsString('/Payments/Pay?id=PAY-UUID-777&lang=am', $response->redirectUrl);

        $http->assertSent(function (Request $req): bool {
            $body = $req->data();

            return mb_strlen($body['Description'], 'UTF-8') === 250
                && $body['Currency'] === '051'
                && $body['Amount'] === 12500.5
                && AmeriaVposDriver::verifyOpaque($body['Opaque'], 'merchant_secret_pw');
        });

        // Reject zero/negative amount and unknown currency.
        $this->assertFalse($driver->checkout(new CheckoutRequest(orderId: 56, amount: 0, currency: 'AMD'))->success);
        $this->assertFalse($driver->checkout(new CheckoutRequest(orderId: 57, amount: 100, currency: 'XYZ'))->success);
    }

    public function test_callback_verifies_opaque_prefers_approved_amount_and_fails_closed_on_empty_status_or_unknown_currency(): void
    {
        $http = new HttpFactory();
        $validOpaque = AmeriaVposDriver::buildOpaque('55', 2855123, 'merchant_secret_pw');

        $http->fake([
            AmeriaVposDriver::DEFAULT_TEST_BASE_URL . '/api/VPOS/GetPaymentDetails' => $http->sequence()
                ->push([
                    'ResponseCode' => '00',
                    'OrderStatus' => 2,
                    'PaymentState' => 'payment_deposited',
                    'OrderID' => '2855123',
                    'Amount' => 15000.00,
                    'ApprovedAmount' => 12500.00,
                    'Currency' => '051',
                    'Opaque' => $validOpaque,
                    'rrn' => '112233445566',
                    'ApprovalCode' => 'APP001',
                ], 200)
                ->push([
                    'ResponseCode' => '00',
                    'OrderStatus' => 2,
                    'Amount' => 12500.00,
                    'Currency' => '051',
                    'Opaque' => '55:2855123:0000000000000000',
                ], 200),
        ]);

        $driver = $this->makeDriver($http);

        $ok = $driver->handleCallback(['paymentID' => 'PAY-1', 'opaque' => $validOpaque]);
        $this->assertTrue($ok->verified);
        $this->assertSame(TransactionStatus::Completed, $ok->status);
        $this->assertSame(12500.00, $ok->amount); // Prefers ApprovedAmount over Amount!
        $this->assertSame('AMD', $ok->currency);

        // Bad Opaque returned inside GetPaymentDetails must reject!
        $badOpaqueDetails = $driver->handleCallback(['paymentID' => 'PAY-2']);
        $this->assertFalse($badOpaqueDetails->verified);

        // Empty status must fail closed.
        $emptyStatus = AmeriaVposDriver::parsePaymentDetails(['ResponseCode' => '00', 'Amount' => 1000], 'PAY-3');
        $this->assertFalse($emptyStatus->verified);
        $this->assertSame(TransactionStatus::Failed, $emptyStatus->status);

        // Unknown currency must fail closed.
        $unknownCurrency = AmeriaVposDriver::parsePaymentDetails([
            'ResponseCode' => '00',
            'OrderStatus' => 2,
            'Amount' => 1000,
            'Currency' => '999',
        ], 'PAY-4');
        $this->assertFalse($unknownCurrency->verified);
        $this->assertSame(TransactionStatus::Failed, $unknownCurrency->status);
    }

    public function test_cancel_payment_does_not_fall_through_to_refund_payment_on_network_error(): void
    {
        $http = new HttpFactory();
        $calls = [];

        $http->fake(function (Request $request) use (&$calls) {
            $calls[] = $request->url();
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $driver = $this->makeDriver($http);
        $ref = new TransactionReference(
            gatewayOrderId: '2855123',
            intRef: 'PAY-UUID-777',
            amount: 10000.00,
            currency: 'AMD',
            status: TransactionStatus::Completed,
            createdAt: new DateTimeImmutable('-1 hour'),
        );

        $result = $driver->refund($ref, 10000.00);

        $this->assertFalse($result->verified);
        $this->assertSame(TransactionStatus::Failed, $result->status);
        // Must ONLY have attempted CancelPayment — NEVER fell through to RefundPayment on network timeout!
        $this->assertCount(1, $calls);
        $this->assertStringEndsWith('/api/VPOS/CancelPayment', $calls[0]);
    }

    public function test_cancel_bank_rejection_falls_through_to_refund_and_capture_works(): void
    {
        $http = new HttpFactory();
        $http->fake([
            AmeriaVposDriver::DEFAULT_TEST_BASE_URL . '/api/VPOS/ConfirmPayment' => $http->response(['ResponseCode' => '00', 'ResponseMessage' => 'OK'], 200),
            AmeriaVposDriver::DEFAULT_TEST_BASE_URL . '/api/VPOS/CancelPayment' => $http->response(['ResponseCode' => '520', 'ResponseMessage' => 'Overtime'], 200),
            AmeriaVposDriver::DEFAULT_TEST_BASE_URL . '/api/VPOS/RefundPayment' => $http->response(['ResponseCode' => '00', 'ResponseMessage' => 'Refunded'], 200),
        ]);

        $driver = $this->makeDriver($http);
        $ref = new TransactionReference(
            gatewayOrderId: '2855123',
            intRef: 'PAY-UUID-777',
            amount: 10000.00,
            currency: 'AMD',
            status: TransactionStatus::Completed,
            createdAt: new DateTimeImmutable('-1 hour'),
        );

        $capture = $driver->capture($ref, 10000.00);
        $this->assertTrue($capture->verified);
        $this->assertSame(TransactionStatus::Completed, $capture->status);

        $refund = $driver->refund($ref, 10000.00);
        $this->assertTrue($refund->verified);
        $this->assertSame(TransactionStatus::Refunded, $refund->status);
    }
}
