<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\FakeDriver;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;
use OonaTools\ArmenianPayments\Tests\TestCase;

final class FakeDriverTest extends TestCase
{
    public function test_facade_fake_records_calls_and_assertions(): void
    {
        $fake = ArmenianPayments::fake();
        $fake->assertNothingCalled();

        $fake->willRedirectTo('https://fake.test/pay/99', gatewayOrderId: 'ORD-99', intRef: 'REF-99');

        $response = ArmenianPayments::driver('ameria')->checkout(new CheckoutRequest(
            orderId: 99,
            amount: 25000.00,
            currency: 'AMD',
            returnUrl: 'https://shop.test/return',
        ));

        $this->assertTrue($response->isRedirect());
        $this->assertSame('https://fake.test/pay/99', $response->redirectUrl);
        $fake->assertCheckoutCount(1);
        $fake->assertCheckoutCalled(fn (CheckoutRequest $req): bool => $req->orderId === '99' && $req->amount === 25000.00);

        $ref = new TransactionReference(gatewayOrderId: 'ORD-99', intRef: 'REF-99', amount: 25000.00, currency: 'AMD');
        $capture = ArmenianPayments::driver('ameria')->capture($ref, 25000.00);
        $this->assertSame(TransactionStatus::Completed, $capture->status);
        $fake->assertCaptureCalled(fn (TransactionReference $r, float $amt): bool => $r->intRef === 'REF-99' && $amt === 25000.00);

        $refund = ArmenianPayments::driver('ameria')->refund($ref, 5000.00, 'Damaged item');
        $this->assertSame(TransactionStatus::Refunded, $refund->status);
        $fake->assertRefundCalled(fn (TransactionReference $r, float $amt, string $reason): bool => $reason === 'Damaged item' && $amt === 5000.00);

        $this->assertInstanceOf(FakeDriver::class, ArmenianPayments::driver('idram'));
        ArmenianPayments::clearFake();
        $this->assertFalse(ArmenianPayments::isFaked());
    }
}
