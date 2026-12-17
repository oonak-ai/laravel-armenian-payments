<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\ArcaIpay;

/**
 * AraratBank (BPC IPay 1.55.1.0) Payment Driver.
 */
final class AraratBankDriver extends AbstractArcaIpayDriver
{
    public const SLUG = 'araratbank';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'AraratBank (vPOS / IPay)';
    }
}
