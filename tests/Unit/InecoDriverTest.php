<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\Ineco\InecoDriver;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use PHPUnit\Framework\TestCase;

final class InecoDriverTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function makeDriver(array $overrides = [], ?HttpFactory $http = null): InecoDriver
    {
        $config = array_replace_recursive([
            'test' => [
                'base_url' => InecoDriver::DEFAULT_BASE_URL,
                'username' => 'ineco_user',
                'password' => 'ineco_pass',
            ],
            'transaction_mode' => 'sale',
            'request_format' => 'json',
            'session_timeout' => 1200,
        ], $overrides);

        return new InecoDriver($config, 'test', 30, $http);
    }

    public function test_checkout_preserves_24_char_trailing_stan_and_supports_preauth(): void
    {
        $http = new HttpFactory();
        $http->fake([
            InecoDriver::DEFAULT_BASE_URL . '/registerPreAuth.do' => $http->response([
                'errorCode' => '0',
                'orderId' => 'INECO-UUID-123',
                'formUrl' => 'https://pg.inecoecom.am/payment/merchants/form?mdOrder=INECO-UUID-123',
            ], 200),
        ]);

        $driver = $this->makeDriver(['transaction_mode' => 'preauth'], $http);
        $longOrder = 'SHOP-PREFIX-2026-ORDER-9876543210'; // 33 chars -> last 24 chars preserved

        $response = $driver->checkout(new CheckoutRequest(
            orderId: 99,
            gatewayOrderId: $longOrder,
            amount: 2500.50,
            currency: 'AMD',
            description: 'Test order',
            returnUrl: 'https://shop.am/return',
        ));

        $this->assertTrue($response->isRedirect());
        $this->assertSame(substr($longOrder, -24), $response->gatewayOrderId);
        $this->assertSame('INECO-UUID-123', $response->intRef);

        $http->assertSent(function (Request $req) use ($longOrder): bool {
            $data = $req->data();

            return $data['orderNumber'] === substr($longOrder, -24)
                && $data['amount'] === '250050'
                && $data['currency'] === '051';
        });
    }

    public function test_parse_extended_status_uses_deposited_and_approved_amounts_and_fails_closed_on_missing_error_code_or_status(): void
    {
        // Completed -> prefers depositedAmount
        $completed = InecoDriver::parseExtendedStatus([
            'ErrorCode' => '0',
            'OrderStatus' => 2,
            'orderNumber' => 'ORD-100',
            'amount' => 1500000,
            'paymentAmountInfo' => ['depositedAmount' => 1200000],
            'currency' => '051',
            'authRefNum' => 'RRN123',
        ], 'PG-UUID-1');
        $this->assertTrue($completed->verified);
        $this->assertSame(TransactionStatus::Completed, $completed->status);
        $this->assertSame(12000.00, $completed->amount);
        $this->assertSame('AMD', $completed->currency);

        // Pre-authorized -> prefers approvedAmount
        $authorized = InecoDriver::parseExtendedStatus([
            'errorCode' => '0',
            'orderStatus' => 1,
            'amount' => 1500000,
            'paymentAmountInfo' => ['approvedAmount' => 1400000],
            'currency' => '840',
        ], 'PG-UUID-2');
        $this->assertTrue($authorized->verified);
        $this->assertSame(TransactionStatus::Authorized, $authorized->status);
        $this->assertSame(14000.00, $authorized->amount);
        $this->assertSame('USD', $authorized->currency);

        // Missing errorCode/ErrorCode MUST fail closed (never silently treated as '0')!
        $missingEc = InecoDriver::parseExtendedStatus([
            'orderStatus' => 2,
            'amount' => 1500000,
            'currency' => '051',
        ], 'PG-UUID-3');
        $this->assertFalse($missingEc->verified);
        $this->assertSame(TransactionStatus::Failed, $missingEc->status);

        // Non-zero PascalCase ErrorCode MUST fail closed!
        $pascalErr = InecoDriver::parseExtendedStatus([
            'ErrorCode' => '5',
            'ErrorMessage' => 'Access denied',
            'orderStatus' => 2,
        ], 'PG-UUID-4');
        $this->assertFalse($pascalErr->verified);

        // Missing orderStatus MUST fail closed!
        $missingStatus = InecoDriver::parseExtendedStatus([
            'errorCode' => '0',
            'amount' => 1500000,
        ], 'PG-UUID-5');
        $this->assertFalse($missingStatus->verified);
    }

    public function test_capture_reverse_and_refund_fail_closed_on_missing_error_code(): void
    {
        $http = new HttpFactory();
        $http->fake([
            InecoDriver::DEFAULT_BASE_URL . '/deposit.do' => $http->sequence()
                ->push(['ErrorCode' => '0'], 200)
                ->push(['orderId' => 'PG-UUID-1'], 200), // missing errorCode -> fail closed!
            InecoDriver::DEFAULT_BASE_URL . '/reverse.do' => $http->response(['errorCode' => '0'], 200),
            InecoDriver::DEFAULT_BASE_URL . '/refund.do' => $http->response(['errorCode' => '0'], 200),
        ]);

        $driver = $this->makeDriver([], $http);

        $authRef = new TransactionReference(
            gatewayOrderId: 'ORD-1',
            intRef: 'PG-UUID-1',
            amount: 5000.00,
            currency: 'AMD',
            status: TransactionStatus::Authorized,
        );

        $this->assertTrue($driver->capture($authRef, 5000.00)->verified);
        $this->assertFalse($driver->capture($authRef, 5000.00)->verified);
        $this->assertSame(TransactionStatus::Refunded, $driver->refund($authRef, 5000.00)->status);

        $settledRef = new TransactionReference(
            gatewayOrderId: 'ORD-1',
            intRef: 'PG-UUID-1',
            amount: 5000.00,
            currency: 'AMD',
            status: TransactionStatus::Completed,
        );
        $this->assertSame(TransactionStatus::PartiallyRefunded, $driver->refund($settledRef, 2000.00)->status);
    }
}
