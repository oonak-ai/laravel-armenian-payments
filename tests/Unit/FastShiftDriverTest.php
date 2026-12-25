<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\FastShift\FastShiftDriver;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use PHPUnit\Framework\TestCase;

final class FastShiftDriverTest extends TestCase
{
    private function makeDriver(?HttpFactory $http = null): FastShiftDriver
    {
        return new FastShiftDriver([
            'test' => [
                'base_url' => FastShiftDriver::DEFAULT_TEST_BASE_URL,
                'bearer_token' => 'fs-secret-bearer-token',
            ],
        ], 'test', 30, $http);
    }

    public function test_checkout_sends_bearer_token_and_uuid_order_number(): void
    {
        $http = new HttpFactory();
        $uuid = FastShiftDriver::generateUuidV4();

        $http->fake([
            FastShiftDriver::DEFAULT_TEST_BASE_URL . '/vpos/order/register' => $http->response([
                'status' => 'OK',
                'data' => [
                    'redirect_url' => 'https://fastshift.am/pay/' . $uuid,
                    'order' => ['order_number' => $uuid],
                ],
            ], 200),
        ]);

        $driver = $this->makeDriver($http);

        $res = $driver->checkout(new CheckoutRequest(
            orderId: 300,
            gatewayOrderId: $uuid,
            amount: 8500.40,
            currency: 'AMD',
            description: 'FastShift Order',
            returnUrl: 'https://shop.am/return',
        ));

        $this->assertTrue($res->isRedirect());
        $this->assertSame($uuid, $res->gatewayOrderId);

        $http->assertSent(function (Request $req) use ($uuid): bool {
            return $req->hasHeader('Authorization', 'Bearer fs-secret-bearer-token')
                && $req->data()['order_number'] === $uuid
                && $req->data()['amount'] === 8500;
        });
    }

    public function test_status_supports_nested_and_flat_shapes_verifies_order_number_and_fails_closed_on_empty_status(): void
    {
        $uuid = FastShiftDriver::generateUuidV4();

        // Nested data.order shape
        $nested = FastShiftDriver::parseStatusResponse([
            'status' => 'OK',
            'data' => [
                'order' => [
                    'order_number' => $uuid,
                    'status' => 'completed',
                    'amount' => '8500',
                    'currency' => '051',
                    'id' => 'FS-TX-1',
                ],
            ],
        ], $uuid);
        $this->assertTrue($nested->verified);
        $this->assertSame(TransactionStatus::Completed, $nested->status);
        $this->assertSame(8500.0, $nested->amount);
        $this->assertSame('AMD', $nested->currency);

        // Flat data.status shape
        $flat = FastShiftDriver::parseStatusResponse([
            'status' => 'OK',
            'data' => [
                'order_number' => $uuid,
                'status' => 'pending',
                'amount' => 8500,
            ],
        ], $uuid);
        $this->assertTrue($flat->verified);
        $this->assertSame(TransactionStatus::Pending, $flat->status);

        // Mismatched order_number MUST fail closed!
        $mismatch = FastShiftDriver::parseStatusResponse([
            'status' => 'OK',
            'data' => [
                'order_number' => FastShiftDriver::generateUuidV4(),
                'status' => 'completed',
                'amount' => 8500,
            ],
        ], $uuid);
        $this->assertFalse($mismatch->verified);
        $this->assertSame(TransactionStatus::Failed, $mismatch->status);

        // Empty status MUST fail closed!
        $emptyStatus = FastShiftDriver::parseStatusResponse([
            'status' => 'OK',
            'data' => [
                'order_number' => $uuid,
                'status' => '',
                'amount' => 8500,
            ],
        ], $uuid);
        $this->assertFalse($emptyStatus->verified);
        $this->assertSame(TransactionStatus::Failed, $emptyStatus->status);

        // Live HTTP callback query
        $http = new HttpFactory();
        $http->fake([
            FastShiftDriver::DEFAULT_TEST_BASE_URL . '/vpos/order/status/' . $uuid => $http->response([
                'status' => 'OK',
                'data' => ['order_number' => $uuid, 'status' => 'paid', 'amount' => 8500],
            ], 200),
        ]);
        $driver = $this->makeDriver($http);
        $cb = $driver->handleCallback(['order_number' => $uuid]);
        $this->assertTrue($cb->verified);
        $this->assertSame(TransactionStatus::Completed, $cb->status);

        $ref = new TransactionReference(gatewayOrderId: $uuid);
        $this->assertSame(TransactionStatus::Unsupported, $driver->capture($ref, 8500.0)->status);
        $this->assertSame(TransactionStatus::Unsupported, $driver->refund($ref, 8500.0)->status);
    }

    public function test_rejects_path_traversal_and_unsafe_order_numbers_before_http_request(): void
    {
        $http = new HttpFactory();
        $http->fake();

        $driver = $this->makeDriver($http);

        $unsafeIds = [
            '../admin',
            '..\\admin',
            'order/123',
            'order\\123',
            'order..123',
            'order.123',
            '.',
            'order 123',
            "order\r\n123",
            "order123\n",
            "order\x00123",
            'order?admin=1',
            'order#frag',
            'order%2f123',
        ];

        foreach ($unsafeIds as $badId) {
            $cb = $driver->handleCallback(['order_number' => $badId]);
            $this->assertFalse($cb->verified, sprintf('Callback accepted unsafe order_number "%s".', $badId));
            $this->assertSame(TransactionStatus::Failed, $cb->status);
            $this->assertSame(400, $cb->httpStatus);

            $status = $driver->fetchStatus(new TransactionReference(gatewayOrderId: $badId));
            $this->assertFalse($status->verified, sprintf('fetchStatus accepted unsafe order_number "%s".', $badId));
            $this->assertSame(TransactionStatus::Failed, $status->status);
        }

        $http->assertNothingSent();
    }

    public function test_rejects_control_chars_in_bearer_token_and_unsafe_urls(): void
    {
        $http = new HttpFactory();
        $http->fake([
            FastShiftDriver::DEFAULT_TEST_BASE_URL . '/vpos/order/register' => $http->response([
                'status' => 'OK',
                'data' => [
                    'redirect_url' => 'http://evil.example/pay',
                    'order' => ['order_number' => FastShiftDriver::generateUuidV4()],
                ],
            ], 200),
        ]);

        // Control chars in bearer_token must be rejected (including trailing newline/tab).
        foreach (["tok\r\nX-Evil: 1", "tok\n", "tok\t", "tok\x7f"] as $badToken) {
            $badTokDriver = new FastShiftDriver([
                'test' => [
                    'base_url' => FastShiftDriver::DEFAULT_TEST_BASE_URL,
                    'bearer_token' => $badToken,
                ],
            ], 'test', 30, $http);
            $this->assertFalse($badTokDriver->isConfigured('test'));
            $res = $badTokDriver->checkout(new CheckoutRequest(
                orderId: 1,
                amount: 1000,
                currency: 'AMD',
                returnUrl: 'https://shop.am/cb',
            ));
            $this->assertFalse($res->success);
        }

        // Non-HTTPS redirect_url from FastShift must be rejected.
        $driver = $this->makeDriver($http);
        $badRedirect = $driver->checkout(new CheckoutRequest(
            orderId: 2,
            amount: 1000,
            currency: 'AMD',
            returnUrl: 'https://shop.am/cb',
        ));
        $this->assertFalse($badRedirect->success);
        $this->assertSame('invalid_redirect_url', $badRedirect->errorCode);
    }
}
