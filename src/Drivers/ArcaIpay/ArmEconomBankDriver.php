<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\ArcaIpay;

/**
 * ArmEconomBank (BPC IPay 1.55.1.0) Payment Driver.
 */
final class ArmEconomBankDriver extends AbstractArcaIpayDriver
{
    public const SLUG = 'armeconombank';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'ArmEconomBank (AEB vPOS)';
    }
}
