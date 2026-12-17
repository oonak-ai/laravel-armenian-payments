<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use OonaTools\ArmenianPayments\Contracts\DriverInterface;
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

/**
 * Manages built-in and custom Armenian payment gateway drivers.
 *
 * @mixin DriverInterface
 */
class PaymentManager
{
    /** @var list<string> */
    public const BUILT_IN_DRIVERS = [
        'acba',
        'ameria',
        'ineco',
        'araratbank',
        'conversebank',
        'armeconombank',
        'idram',
        'telcell',
        'fastshift',
    ];

    /** @var array<string, DriverInterface> */
    protected array $drivers = [];

    /** @var array<string, Closure> */
    protected array $customCreators = [];

    protected ?FakeDriver $fakeDriver = null;

    public function __construct(
        protected Container $container,
    ) {
    }

    public function getDefaultDriver(): string
    {
        return strtolower(trim((string) $this->config('default', 'acba')));
    }

    /**
     * Resolve a driver instance by name (or the configured default).
     */
    public function driver(?string $name = null): DriverInterface
    {
        if ($this->fakeDriver !== null) {
            return $this->fakeDriver;
        }

        $name = $name !== null && trim($name) !== ''
            ? strtolower(trim($name))
            : $this->getDefaultDriver();

        if (! isset($this->drivers[$name])) {
            $this->drivers[$name] = $this->createDriver($name);
        }

        return $this->drivers[$name];
    }

    /**
     * Register a custom driver creator Closure.
     */
    public function extend(string $driver, Closure $callback): self
    {
        $slug = strtolower(trim($driver));
        $this->customCreators[$slug] = $callback;
        unset($this->drivers[$slug]);

        return $this;
    }

    /**
     * Return all currently instantiated driver instances.
     *
     * @return array<string, DriverInterface>
     */
    public function drivers(): array
    {
        return $this->drivers;
    }

    /**
     * Return all available driver slugs (built-in + custom registered).
     *
     * @return list<string>
     */
    public function availableDrivers(): array
    {
        return array_values(array_unique(array_merge(
            self::BUILT_IN_DRIVERS,
            array_keys($this->customCreators),
        )));
    }

    public function hasDriver(string $driver): bool
    {
        return in_array(strtolower(trim($driver)), $this->availableDrivers(), true);
    }

    /**
     * Swap all driver resolution to an in-memory FakeDriver for testing.
     */
    public function fake(?FakeDriver $fake = null): FakeDriver
    {
        $this->fakeDriver = $fake ?? new FakeDriver();

        return $this->fakeDriver;
    }

    public function isFaked(): bool
    {
        return $this->fakeDriver !== null;
    }

    public function clearFake(): void
    {
        $this->fakeDriver = null;
    }

    public function forgetDrivers(): self
    {
        $this->drivers = [];

        return $this;
    }

    protected function createDriver(string $name): DriverInterface
    {
        if (isset($this->customCreators[$name])) {
            $instance = ($this->customCreators[$name])($this->container, $this->driverConfig($name));
            if (! $instance instanceof DriverInterface) {
                throw new InvalidArgumentException(sprintf('Custom Armenian payment driver [%s] must implement DriverInterface.', $name));
            }

            return $instance;
        }

        $driverConfig = $this->driverConfig($name);
        $env = (string) $this->config('environment', 'test');
        $timeout = (int) $this->config('http_timeout', 30);
        $http = $this->resolveHttpFactory();

        return match ($name) {
            'acba' => new AcbaWay4Driver($driverConfig, $env, $timeout, $http),
            'ameria' => new AmeriaVposDriver($driverConfig, $env, $timeout, $http),
            'ineco' => new InecoDriver($driverConfig, $env, $timeout, $http),
            'araratbank' => new AraratBankDriver($driverConfig, $env, $timeout, $http),
            'conversebank' => new ConverseBankDriver($driverConfig, $env, $timeout, $http),
            'armeconombank' => new ArmEconomBankDriver($driverConfig, $env, $timeout, $http),
            'idram' => new IdramDriver($driverConfig, $env, $timeout, $http),
            'telcell' => new TelcellDriver($driverConfig, $env, $timeout, $http),
            'fastshift' => new FastShiftDriver($driverConfig, $env, $timeout, $http),
            default => throw new InvalidArgumentException(sprintf('Unsupported Armenian payment driver [%s].', $name)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function driverConfig(string $name): array
    {
        $drivers = $this->config('drivers', []);
        if (is_array($drivers) && isset($drivers[$name]) && is_array($drivers[$name])) {
            return $drivers[$name];
        }

        return [];
    }

    protected function config(string $key, mixed $default = null): mixed
    {
        if ($this->container->bound('config')) {
            return $this->container->make('config')->get('armenian-payments.' . $key, $default);
        }

        return $default;
    }

    protected function resolveHttpFactory(): HttpFactory
    {
        if ($this->container->bound(HttpFactory::class)) {
            $resolved = $this->container->make(HttpFactory::class);
            if ($resolved instanceof HttpFactory) {
                return $resolved;
            }
        }

        return new HttpFactory();
    }

    /**
     * Dynamically proxy calls to the default driver.
     *
     * @param list<mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver()->{$method}(...$parameters);
    }
}
