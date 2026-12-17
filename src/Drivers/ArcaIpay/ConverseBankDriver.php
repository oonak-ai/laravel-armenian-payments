<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\ArcaIpay;

/**
 * Converse Bank (BPC IPay 1.55.1.0) Payment Driver.
 */
final class ConverseBankDriver extends AbstractArcaIpayDriver
{
    public const SLUG = 'conversebank';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Converse Bank (vPOS / IPay)';
    }
}
