<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests;

use OonaTools\ArmenianPayments\ArmenianPaymentsServiceProvider;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ArmenianPaymentsServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'ArmenianPayments' => ArmenianPayments::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
    }
}
