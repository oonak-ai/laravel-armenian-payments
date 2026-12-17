<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use OonaTools\ArmenianPayments\Support\Currency;
use PHPUnit\Framework\TestCase;

final class CurrencyTest extends TestCase
{
    public function test_converts_supported_iso_4217_codes(): void
    {
        $this->assertSame('051', Currency::toNumeric('AMD'));
        $this->assertSame('840', Currency::toNumeric('usd'));
        $this->assertSame('978', Currency::toNumeric(' EUR '));
        $this->assertSame('643', Currency::toNumeric('RUB'));

        $this->assertSame('AMD', Currency::toAlpha('051'));
        $this->assertSame('AMD', Currency::toAlpha('51'));
        $this->assertSame('AMD', Currency::toAlpha('֏'));
        $this->assertSame('USD', Currency::toAlpha('840'));
        $this->assertSame('EUR', Currency::toAlpha('978'));
        $this->assertSame('RUB', Currency::toAlpha('643'));
    }

    public function test_fails_closed_on_unknown_currencies(): void
    {
        $this->assertNull(Currency::toNumeric('XYZ'));
        $this->assertNull(Currency::toNumeric('BTC'));
        $this->assertNull(Currency::toNumeric(''));

        $this->assertNull(Currency::toAlpha('999'));
        $this->assertNull(Currency::toAlpha('XYZ'));
        $this->assertNull(Currency::toAlpha(''));

        $this->assertNull(Currency::decimals('XYZ'));
        $this->assertNull(Currency::toMinorUnits(100.00, 'XYZ'));
        $this->assertNull(Currency::fromMinorUnits(10000, 'XYZ'));
        $this->assertFalse(Currency::isSupported('XYZ', ['AMD', 'USD']));
    }

    public function test_handles_two_decimal_and_zero_decimal_minor_units(): void
    {
        $this->assertSame(150050, Currency::toMinorUnits(1500.50, 'AMD'));
        $this->assertSame(1500.50, Currency::fromMinorUnits(150050, 'AMD'));

        $this->assertSame(1501, Currency::toMinorUnits(1500.60, 'AMD', zeroDecimal: true));
        $this->assertSame(1501.0, Currency::fromMinorUnits(1501, 'AMD', zeroDecimal: true));

        $this->assertSame('1500.50', Currency::formatDecimal(1500.5, 2));
        $this->assertSame('1500', Currency::formatDecimal(1500.0, 0));
    }
}
