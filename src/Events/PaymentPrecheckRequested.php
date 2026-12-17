<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Events;

use Illuminate\Support\Facades\Event;
use OonaTools\ArmenianPayments\Data\TransactionResult;

final class PaymentPrecheckRequested
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $driver,
        public readonly TransactionResult $result,
        public readonly array $payload = [],
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function dispatch(string $driver, TransactionResult $result, array $payload = []): void
    {
        Event::dispatch(new self($driver, $result, $payload));
    }
}
