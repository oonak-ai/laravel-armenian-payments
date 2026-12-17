<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Feature;

use InvalidArgumentException;
use OonaTools\ArmenianPayments\Drivers\AcbaWay4\AcbaWay4Driver;
use OonaTools\ArmenianPayments\Drivers\AmeriaVpos\AmeriaVposDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\AraratBankDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\ArmEconomBankDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\ConverseBankDriver;
use OonaTools\ArmenianPayments\Drivers\FakeDriver;
use OonaTools\ArmenianPayments\Drivers\FastShift\FastShiftDriver;
use OonaTools\ArmenianPayments\Drivers\Idram\IdramDriver;
use OonaTools\ArmenianPayments\Drivers\Ineco\InecoDriver;
use OonaTools\ArmenianPayments\Drivers\Telcell\TelcellDriver;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;
use OonaTools\ArmenianPayments\Tests\TestCase;

final class PaymentManagerTest extends TestCase
{
    public function test_resolves_all_nine_built_in_drivers(): void
    {
        $expected = [
            'acba' => AcbaWay4Driver::class,
            'ameria' => AmeriaVposDriver::class,
            'ineco' => InecoDriver::class,
            'araratbank' => AraratBankDriver::class,
            'conversebank' => ConverseBankDriver::class,
            'armeconombank' => ArmEconomBankDriver::class,
            'idram' => IdramDriver::class,
            'telcell' => TelcellDriver::class,
            'fastshift' => FastShiftDriver::class,
        ];

        $this->assertSame(array_keys($expected), ArmenianPayments::availableDrivers());

        foreach ($expected as $slug => $class) {
            $driver = ArmenianPayments::driver($slug);
            $this->assertInstanceOf($class, $driver);
            $this->assertSame($slug, $driver->slug());
        }
    }

    public function test_supports_custom_driver_extension_and_rejects_unknown_driver(): void
    {
        ArmenianPayments::extend('custom_bank', fn (): FakeDriver => new FakeDriver('custom_bank'));

        $this->assertContains('custom_bank', ArmenianPayments::availableDrivers());
        $this->assertSame('custom_bank', ArmenianPayments::driver('custom_bank')->slug());

        $this->expectException(InvalidArgumentException::class);
        ArmenianPayments::driver('nonexistent_bank');
    }

    public function test_routes_are_disabled_by_default(): void
    {
        $this->assertFalse((bool) config('armenian-payments.routes.enabled'));

        $this->post('/armenian-payments/idram/callback', ['EDP_PRECHECK' => 'YES'])
            ->assertNotFound();
    }
}
