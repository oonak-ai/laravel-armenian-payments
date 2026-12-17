<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Enums;

enum TransactionStatus: string
{
    case Completed = 'completed';
    case Authorized = 'authorized';
    case Pending = 'pending';
    case PrecheckOk = 'precheck_ok';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';
    case Unsupported = 'unsupported';

    public function isSuccessful(): bool
    {
        return match ($this) {
            self::Completed, self::Authorized, self::PrecheckOk, self::Refunded, self::PartiallyRefunded => true,
            default => false,
        };
    }

    public function isSettlement(): bool
    {
        return $this === self::Completed || $this === self::Authorized;
    }
}
