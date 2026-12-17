<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Data;

use OonaTools\ArmenianPayments\Enums\TransactionStatus;

final class TransactionResult
{
    public readonly ?string $currency;

    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly bool $verified,
        public readonly TransactionStatus $status,
        public readonly string $gatewayOrderId = '',
        public readonly string $rrn = '',
        public readonly string $intRef = '',
        public readonly string $approvalCode = '',
        public readonly string $trtype = '',
        public readonly string $actionCode = '',
        public readonly string $responseCode = '',
        public readonly ?float $amount = null,
        ?string $currency = null,
        public readonly string $cardMasked = '',
        public readonly string $message = '',
        public readonly string $httpReply = 'OK',
        public readonly int $httpStatus = 200,
        public readonly array $raw = [],
        public readonly string $driver = '',
    ) {
        $trimmedCurrency = $currency !== null ? strtoupper(trim($currency)) : null;
        $this->currency = ($trimmedCurrency !== null && $trimmedCurrency !== '') ? $trimmedCurrency : null;
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function rejected(string $message, array $raw = [], string $driver = ''): self
    {
        return new self(
            verified: false,
            status: TransactionStatus::Failed,
            message: $message,
            httpReply: 'INVALID',
            httpStatus: 400,
            raw: $raw,
            driver: $driver,
        );
    }

    public static function unsupported(string $message = '', string $driver = ''): self
    {
        return new self(
            verified: false,
            status: TransactionStatus::Unsupported,
            message: $message !== '' ? $message : 'This operation is not supported by the selected payment driver.',
            httpReply: 'UNSUPPORTED',
            httpStatus: 400,
            driver: $driver,
        );
    }

    public function isSuccessful(): bool
    {
        return $this->verified && $this->status->isSuccessful();
    }

    public function isSettlement(): bool
    {
        return $this->verified && $this->status->isSettlement();
    }

    public function primaryReference(): string
    {
        if ($this->rrn !== '') {
            return $this->rrn;
        }
        if ($this->intRef !== '') {
            return $this->intRef;
        }

        return $this->gatewayOrderId;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'verified' => $this->verified,
            'status' => $this->status->value,
            'gateway_order_id' => $this->gatewayOrderId,
            'rrn' => $this->rrn,
            'int_ref' => $this->intRef,
            'approval_code' => $this->approvalCode,
            'trtype' => $this->trtype,
            'action_code' => $this->actionCode,
            'response_code' => $this->responseCode,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'card_masked' => $this->cardMasked,
            'message' => $this->message,
            'http_reply' => $this->httpReply,
            'http_status' => $this->httpStatus,
            'driver' => $this->driver,
        ];
    }
}
