<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use OonaTools\ArmenianPayments\Contracts\DriverInterface;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Drivers\FakeDriver;
use OonaTools\ArmenianPayments\PaymentManager;

/**
 * @method static DriverInterface driver(?string $name = null)
 * @method static PaymentManager extend(string $driver, Closure $callback)
 * @method static array<string, DriverInterface> drivers()
 * @method static list<string> availableDrivers()
 * @method static bool hasDriver(string $driver)
 * @method static string getDefaultDriver()
 * @method static bool isFaked()
 * @method static void clearFake()
 * @method static CheckoutResponse checkout(CheckoutRequest $request)
 * @method static TransactionResult handleCallback(array<string, mixed> $payload, string $context = 'callback')
 * @method static TransactionResult capture(TransactionReference $reference, float $amount)
 * @method static TransactionResult refund(TransactionReference $reference, float $amount, string $reason = '')
 * @method static TransactionResult fetchStatus(TransactionReference $reference)
 *
 * @see PaymentManager
 */
final class ArmenianPayments extends Facade
{
    public static function fake(?FakeDriver $fake = null): FakeDriver
    {
        /** @var PaymentManager $manager */
        $manager = static::getFacadeRoot();

        return $manager->fake($fake);
    }

    protected static function getFacadeAccessor(): string
    {
        return PaymentManager::class;
    }
}
