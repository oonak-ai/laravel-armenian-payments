<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\AbstractArcaIpayDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\AraratBankDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\ArmEconomBankDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\ConverseBankDriver;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use PHPUnit\Framework\TestCase;

final class ArcaIpayDriversTest extends TestCase
{
    public function test_all_three_arca_ipay_banks_expose_distinct_identities_and_live_currency_credentials(): void
    {
        $http = new HttpFactory();
        $http->fake([
            AbstractArcaIpayDriver::DEFAULT_LIVE_BASE_URL . '/register.do' => $http->response([
                'errorCode' => '0',
                'orderId' => 'ARCA-UUID-555',
                'formUrl' => 'https://ipay.arca.am/payment/merchants/form?mdOrder=ARCA-UUID-555',
            ], 200),
        ]);

        $config = [
            'live' => [
                'base_url' => AbstractArcaIpayDriver::DEFAULT_LIVE_BASE_URL,
                'username' => 'amd_merchant',
                'password' => 'amd_pass',
                'usd_username' => 'usd_merchant',
                'usd_password' => 'usd_pass',
            ],
            'force_3ds2' => true,
        ];

        $ararat = new AraratBankDriver($config, 'live', 30, $http);
        $converse = new ConverseBankDriver($config, 'live', 30, $http);
        $aeb = new ArmEconomBankDriver($config, 'live', 30, $http);

        $this->assertSame('araratbank', $ararat->slug());
        $this->assertSame('conversebank', $converse->slug());
        $this->assertSame('armeconombank', $aeb->slug());

        $usdCheckout = $ararat->checkout(new CheckoutRequest(
            orderId: 500,
            amount: 45.25,
            currency: 'USD',
            description: 'USD Order',
            returnUrl: 'https://shop.am/return',
            environment: 'live',
        ));

        $this->assertTrue($usdCheckout->isRedirect());
        $this->assertSame('ARCA-UUID-555', $usdCheckout->intRef);

        $http->assertSent(function (Request $req): bool {
            $data = $req->data();

            return $data['userName'] === 'usd_merchant'
                && $data['password'] === 'usd_pass'
                && $data['currency'] === '840'
                && $data['amount'] === '4525'
                && $data['jsonParams'] === '{"FORCE_3DS2":"true"}';
        });
    }

    public function test_parse_order_status_fails_closed_on_missing_error_code_or_order_status(): void
    {
        $valid = AbstractArcaIpayDriver::parseOrderStatus([
            'errorCode' => '0',
            'orderStatus' => 2,
            'orderNumber' => 'ORD-500',
            'amount' => 4525,
            'currency' => '840',
        ], 'ARCA-UUID-555', '', 'conversebank');

        $this->assertTrue($valid->verified);
        $this->assertSame(TransactionStatus::Completed, $valid->status);
        $this->assertSame(45.25, $valid->amount);
        $this->assertSame('USD', $valid->currency);
        $this->assertSame('conversebank', $valid->driver);

        // Missing errorCode fails closed.
        $noEc = AbstractArcaIpayDriver::parseOrderStatus([
            'orderStatus' => 2,
            'amount' => 4525,
        ], 'ARCA-UUID-555');
        $this->assertFalse($noEc->verified);

        // Missing orderStatus fails closed.
        $noStatus = AbstractArcaIpayDriver::parseOrderStatus([
            'errorCode' => '0',
            'amount' => 4525,
        ], 'ARCA-UUID-555');
        $this->assertFalse($noStatus->verified);
    }

    public function test_capture_refund_and_status_check_work_on_aeb(): void
    {
        $http = new HttpFactory();
        $http->fake([
            AbstractArcaIpayDriver::DEFAULT_TEST_BASE_URL . '/deposit.do' => $http->response(['errorCode' => '0'], 200),
            AbstractArcaIpayDriver::DEFAULT_TEST_BASE_URL . '/refund.do' => $http->response(['errorCode' => '0'], 200),
            AbstractArcaIpayDriver::DEFAULT_TEST_BASE_URL . '/getOrderStatusExtended.do' => $http->response([
                'errorCode' => '0',
                'orderStatus' => 2,
                'amount' => 100000,
                'currency' => '051',
            ], 200),
        ]);

        $driver = new ArmEconomBankDriver([
            'test' => [
                'username' => 'aeb_user',
                'password' => 'aeb_pass',
            ],
        ], 'test', 30, $http);

        $ref = new TransactionReference(
            gatewayOrderId: 'ORD-700',
            intRef: 'AEB-UUID-700',
            amount: 1000.00,
            currency: 'AMD',
            status: TransactionStatus::Completed,
        );

        $this->assertTrue($driver->capture($ref, 1000.00)->verified);
        $this->assertSame(TransactionStatus::Refunded, $driver->refund($ref, 1000.00)->status);
        $this->assertSame(TransactionStatus::Completed, $driver->fetchStatus($ref)->status);
    }

    public function test_fails_closed_on_unknown_currency_in_callback_capture_refund_and_status(): void
    {
        $http = new HttpFactory();
        $http->fake();

        $driver = new AraratBankDriver([
            'test' => [
                'username' => 'ararat_user',
                'password' => 'ararat_pass',
            ],
        ], 'test', 30, $http);

        $cb = $driver->handleCallback(['orderId' => 'UUID-1', 'currency' => 'XYZ']);
        $this->assertFalse($cb->verified);
        $this->assertSame(TransactionStatus::Failed, $cb->status);
        $this->assertSame(400, $cb->httpStatus);

        $badRef = new TransactionReference(
            gatewayOrderId: 'ORD-701',
            intRef: 'UUID-1',
            amount: 1000.00,
            currency: 'XYZ',
            status: TransactionStatus::Completed,
        );

        $this->assertFalse($driver->capture($badRef, 1000.00)->verified);
        $this->assertFalse($driver->refund($badRef, 1000.00)->verified);
        $this->assertFalse($driver->fetchStatus($badRef)->verified);

        $http->assertNothingSent();
    }

    public function test_checkout_preserves_trailing_stan_digits_when_order_id_exceeds_32_chars(): void
    {
        $http = new HttpFactory();
        $http->fake([
            AbstractArcaIpayDriver::DEFAULT_TEST_BASE_URL . '/register.do' => $http->response([
                'errorCode' => '0',
                'orderId' => 'ARCA-UUID-LONG',
                'formUrl' => 'https://ipaytest.arca.am:8445/payment/form?mdOrder=ARCA-UUID-LONG',
            ], 200),
        ]);

        $driver = new ConverseBankDriver([
            'test' => [
                'username' => 'conv_user',
                'password' => 'conv_pass',
            ],
        ], 'test', 30, $http);

        $longOrderId = 'TENANT-PREFIX-20261217-00000000-STAN998877';
        $expectedOrderNumber = substr($longOrderId, -32);

        $response = $driver->checkout(new CheckoutRequest(
            orderId: 'long-1',
            gatewayOrderId: $longOrderId,
            amount: 2500.00,
            currency: 'AMD',
            returnUrl: 'https://shop.am/return',
        ));

        $this->assertTrue($response->isRedirect());
        $this->assertSame($expectedOrderNumber, $response->gatewayOrderId);
        $this->assertStringEndsWith('STAN998877', $response->gatewayOrderId);

        $http->assertSent(fn (Request $req): bool => $req->data()['orderNumber'] === $expectedOrderNumber);
    }

    public function test_partial_live_multi_currency_credentials_fail_closed_without_amd_fallback(): void
    {
        $http = new HttpFactory();
        $http->fake();

        // Only usd_username configured (missing usd_password) and only eur_password configured (missing eur_username).
        $driver = new AraratBankDriver([
            'live' => [
                'base_url' => AbstractArcaIpayDriver::DEFAULT_LIVE_BASE_URL,
                'username' => 'amd_merchant',
                'password' => 'amd_pass',
                'usd_username' => 'usd_merchant_only',
                'eur_password' => 'eur_pass_only',
            ],
        ], 'live', 30, $http);

        $usdRes = $driver->checkout(new CheckoutRequest(
            orderId: 901,
            amount: 50.00,
            currency: 'USD',
            returnUrl: 'https://shop.am/return',
            environment: 'live',
        ));
        $this->assertFalse($usdRes->success);
        $this->assertSame('config_incomplete', $usdRes->errorCode);

        $eurRes = $driver->checkout(new CheckoutRequest(
            orderId: 902,
            amount: 50.00,
            currency: 'EUR',
            returnUrl: 'https://shop.am/return',
            environment: 'live',
        ));
        $this->assertFalse($eurRes->success);
        $this->assertSame('config_incomplete', $eurRes->errorCode);

        $http->assertNothingSent();
    }
}
