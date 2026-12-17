<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Contracts;

use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Data\TransactionResult;

interface DriverInterface
{
    public function slug(): string;

    public function name(): string;

    /**
     * @return list<string>
     */
    public function supportedCurrencies(): array;

    public function supportsPreAuth(): bool;

    public function supportsRefund(): bool;

    public function supportsStatusCheck(): bool;

    public function isConfigured(?string $environment = null): bool;

    public function checkout(CheckoutRequest $request): CheckoutResponse;

    /**
     * @param array<string, mixed> $payload
     */
    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult;

    public function capture(TransactionReference $reference, float $amount): TransactionResult;

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult;

    public function fetchStatus(TransactionReference $reference): TransactionResult;
}
