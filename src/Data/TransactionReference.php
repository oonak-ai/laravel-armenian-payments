<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Data;

use DateTimeImmutable;
use DateTimeInterface;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;

final class TransactionReference
{
    public readonly string $gatewayOrderId;
    public readonly string $intRef;
    public readonly string $rrn;
    public readonly ?float $amount;
    public readonly string $currency;
    public readonly ?TransactionStatus $status;
    public readonly ?string $environment;
    public readonly ?DateTimeInterface $createdAt;

    /** @var array<string, mixed> */
    public readonly array $meta;

    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        string $gatewayOrderId = '',
        string $intRef = '',
        string $rrn = '',
        ?float $amount = null,
        string $currency = 'AMD',
        ?TransactionStatus $status = null,
        ?string $environment = null,
        ?DateTimeInterface $createdAt = null,
        array $meta = [],
    ) {
        if ($amount !== null && ! is_finite($amount)) {
            throw new \InvalidArgumentException('Transaction reference amount must be a finite number.');
        }

        $this->gatewayOrderId = trim($gatewayOrderId, ' ');
        $this->intRef = trim($intRef, ' ');
        $this->rrn = trim($rrn, ' ');
        $this->amount = $amount;
        $this->currency = strtoupper(trim($currency));
        $this->status = $status;
        $this->environment = $environment !== null ? (strtolower(trim($environment)) === 'live' ? 'live' : 'test') : null;
        $this->createdAt = $createdAt;
        $this->meta = $meta;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $status = null;
        if (isset($data['status'])) {
            $status = $data['status'] instanceof TransactionStatus
                ? $data['status']
                : TransactionStatus::tryFrom((string) $data['status']);
        }

        $createdAt = null;
        if (isset($data['created_at']) || isset($data['createdAt'])) {
            $rawDate = $data['created_at'] ?? $data['createdAt'];
            if ($rawDate instanceof DateTimeInterface) {
                $createdAt = $rawDate;
            } elseif (is_string($rawDate) && trim($rawDate) !== '') {
                $createdAt = new DateTimeImmutable($rawDate);
            }
        }

        return new self(
            gatewayOrderId: (string) ($data['gateway_order_id'] ?? $data['gatewayOrderId'] ?? ''),
            intRef: (string) ($data['int_ref'] ?? $data['intRef'] ?? ''),
            rrn: (string) ($data['rrn'] ?? ''),
            amount: isset($data['amount']) && is_numeric($data['amount']) ? (float) $data['amount'] : null,
            currency: (string) ($data['currency'] ?? 'AMD'),
            status: $status,
            environment: isset($data['environment']) ? (string) $data['environment'] : null,
            createdAt: $createdAt,
            meta: isset($data['meta']) && is_array($data['meta']) ? $data['meta'] : [],
        );
    }
}
