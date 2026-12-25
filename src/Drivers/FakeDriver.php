<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers;

use OonaTools\ArmenianPayments\Contracts\DriverInterface;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use PHPUnit\Framework\Assert;

/**
 * In-memory test double for ArmenianPayments::fake().
 */
final class FakeDriver implements DriverInterface
{
    /** @var list<CheckoutRequest> */
    public array $checkouts = [];

    /** @var list<array{payload: array<string, mixed>, context: string}> */
    public array $callbacks = [];

    /** @var list<array{reference: TransactionReference, amount: float}> */
    public array $captures = [];

    /** @var list<array{reference: TransactionReference, amount: float, reason: string}> */
    public array $refunds = [];

    /** @var list<TransactionReference> */
    public array $statusChecks = [];

    private ?CheckoutResponse $nextCheckoutResponse = null;
    private ?TransactionResult $nextCallbackResult = null;
    private ?TransactionResult $nextCaptureResult = null;
    private ?TransactionResult $nextRefundResult = null;
    private ?TransactionResult $nextStatusResult = null;

    public function __construct(
        private string $slug = 'fake',
    ) {
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function name(): string
    {
        return 'Fake Armenian Payment Driver';
    }

    public function supportedCurrencies(): array
    {
        return ['AMD', 'USD', 'EUR', 'RUB'];
    }

    public function supportsPreAuth(): bool
    {
        return true;
    }

    public function supportsRefund(): bool
    {
        return true;
    }

    public function supportsStatusCheck(): bool
    {
        return true;
    }

    public function isConfigured(?string $environment = null): bool
    {
        return true;
    }

    public function willCheckoutWith(CheckoutResponse $response): self
    {
        $this->nextCheckoutResponse = $response;

        return $this;
    }

    public function willRedirectTo(string $url, string $gatewayOrderId = 'FAKE-ORDER-1', string $intRef = 'FAKE-REF-1'): self
    {
        $this->nextCheckoutResponse = CheckoutResponse::redirect($url, $gatewayOrderId, $intRef);

        return $this;
    }

    public function willReturnCallbackResult(TransactionResult $result): self
    {
        $this->nextCallbackResult = $result;

        return $this;
    }

    public function willReturnCaptureResult(TransactionResult $result): self
    {
        $this->nextCaptureResult = $result;

        return $this;
    }

    public function willReturnRefundResult(TransactionResult $result): self
    {
        $this->nextRefundResult = $result;

        return $this;
    }

    public function willReturnStatusResult(TransactionResult $result): self
    {
        $this->nextStatusResult = $result;

        return $this;
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $this->checkouts[] = $request;

        if ($this->nextCheckoutResponse !== null) {
            return $this->nextCheckoutResponse;
        }

        return CheckoutResponse::redirect(
            redirectUrl: 'https://fake-gateway.test/pay/' . $request->gatewayOrderId,
            gatewayOrderId: $request->gatewayOrderId,
            intRef: 'FAKE-' . $request->gatewayOrderId,
        );
    }

    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
    {
        $this->callbacks[] = [
            'payload' => $payload,
            'context' => $context,
        ];

        if ($this->nextCallbackResult !== null) {
            return $this->nextCallbackResult;
        }

        return new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            gatewayOrderId: (string) ($payload['ORDER'] ?? $payload['orderId'] ?? $payload['EDP_BILL_NO'] ?? $payload['ap_order'] ?? 'FAKE-ORDER-1'),
            rrn: 'FAKE-RRN-001',
            intRef: 'FAKE-INT-001',
            amount: isset($payload['AMOUNT']) && is_numeric($payload['AMOUNT']) ? (float) $payload['AMOUNT'] : 1000.0,
            currency: 'AMD',
            message: 'Fake payment completed.',
            httpReply: 'OK',
            httpStatus: 200,
            raw: $payload,
            driver: $this->slug,
        );
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        $this->captures[] = [
            'reference' => $reference,
            'amount' => $amount,
        ];

        if ($this->nextCaptureResult !== null) {
            return $this->nextCaptureResult;
        }

        return new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $reference->intRef,
            amount: $amount,
            currency: $reference->currency,
            message: 'Fake capture completed.',
            driver: $this->slug,
        );
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        $this->refunds[] = [
            'reference' => $reference,
            'amount' => $amount,
            'reason' => $reason,
        ];

        if ($this->nextRefundResult !== null) {
            return $this->nextRefundResult;
        }

        return new TransactionResult(
            verified: true,
            status: TransactionStatus::Refunded,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $reference->intRef,
            amount: $amount,
            currency: $reference->currency,
            message: 'Fake refund completed.',
            driver: $this->slug,
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        $this->statusChecks[] = $reference;

        if ($this->nextStatusResult !== null) {
            return $this->nextStatusResult;
        }

        return new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $reference->intRef,
            amount: $reference->amount ?? 1000.0,
            currency: $reference->currency,
            message: 'Fake status completed.',
            driver: $this->slug,
        );
    }

    public function assertCheckoutCount(int $expected): void
    {
        Assert::assertCount($expected, $this->checkouts, sprintf('Expected %d checkout calls, got %d.', $expected, count($this->checkouts)));
    }

    public function assertCheckoutCalled(?callable $callback = null): void
    {
        Assert::assertNotEmpty($this->checkouts, 'Expected at least one checkout call, but none were recorded.');
        if ($callback !== null) {
            $matched = array_filter($this->checkouts, $callback);
            Assert::assertNotEmpty($matched, 'No recorded checkout matched the given assertion predicate.');
        }
    }

    public function assertCaptureCalled(?callable $callback = null): void
    {
        Assert::assertNotEmpty($this->captures, 'Expected at least one capture call, but none were recorded.');
        if ($callback !== null) {
            $matched = array_filter($this->captures, static fn (array $entry): bool => (bool) $callback($entry['reference'], $entry['amount']));
            Assert::assertNotEmpty($matched, 'No recorded capture matched the given assertion predicate.');
        }
    }

    public function assertRefundCalled(?callable $callback = null): void
    {
        Assert::assertNotEmpty($this->refunds, 'Expected at least one refund call, but none were recorded.');
        if ($callback !== null) {
            $matched = array_filter($this->refunds, static fn (array $entry): bool => (bool) $callback($entry['reference'], $entry['amount'], $entry['reason']));
            Assert::assertNotEmpty($matched, 'No recorded refund matched the given assertion predicate.');
        }
    }

    public function assertNothingCalled(): void
    {
        Assert::assertEmpty($this->checkouts, 'Expected no checkout calls.');
        Assert::assertEmpty($this->callbacks, 'Expected no callback calls.');
        Assert::assertEmpty($this->captures, 'Expected no capture calls.');
        Assert::assertEmpty($this->refunds, 'Expected no refund calls.');
        Assert::assertEmpty($this->statusChecks, 'Expected no status check calls.');
    }
}
