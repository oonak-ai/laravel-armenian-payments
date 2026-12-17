<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Telcell;

use Illuminate\Http\Client\Factory as HttpFactory;
use OonaTools\ArmenianPayments\Contracts\DriverInterface;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Drivers\Concerns\MakesHttpRequests;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Support\Currency;

/**
 * Telcell Wallet Payment Driver (Official WEB Protocol v1).
 */
final class TelcellDriver implements DriverInterface
{
    use MakesHttpRequests;

    public const SLUG = 'telcell';
    public const DEFAULT_GATEWAY_URL = 'https://telcellmoney.am/invoices';
    public const CURRENCY_SYMBOL = Currency::AMD_SYMBOL;

    private const SUPPORTED_CURRENCIES = ['AMD'];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        array $config = [],
        string $defaultEnvironment = 'test',
        int $httpTimeout = 30,
        ?HttpFactory $http = null,
    ) {
        $this->config = $config;
        $this->defaultEnvironment = $defaultEnvironment;
        $this->httpTimeout = $httpTimeout;
        $this->http = $http ?? new HttpFactory();
    }

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Telcell Wallet';
    }

    public function supportedCurrencies(): array
    {
        return self::SUPPORTED_CURRENCIES;
    }

    public function supportsPreAuth(): bool
    {
        return false;
    }

    public function supportsRefund(): bool
    {
        return false;
    }

    public function supportsStatusCheck(): bool
    {
        return false;
    }

    public function isConfigured(?string $environment = null): bool
    {
        $creds = $this->resolveCredentials($this->resolveEnvironment($environment));

        return $creds['gateway_url'] !== ''
            && $creds['issuer'] !== ''
            && $creds['shop_key'] !== '';
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return CheckoutResponse::failure(
                'Telcell Wallet credentials are incomplete. Please check configuration.',
                'config_incomplete',
            );
        }

        if (! Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)) {
            return CheckoutResponse::failure(
                'Telcell Wallet only supports AMD currency.',
                'unsupported_currency',
            );
        }

        if (! is_finite($request->amount) || $request->amount <= 0) {
            return CheckoutResponse::failure(
                'Payment amount must be greater than zero.',
                'invalid_amount',
            );
        }

        $amount = $request->amount;
        $price = floor($amount) === $amount
            ? (string) (int) round($amount)
            : Currency::formatDecimal($amount, 2);

        $currency = self::CURRENCY_SYMBOL;
        $productB64 = base64_encode(mb_substr($this->sanitizeText($request->description), 0, 200, 'UTF-8'));
        $issuerIdB64 = base64_encode($request->gatewayOrderId);
        $validDays = (string) max(1, min(30, (int) ($this->config['valid_days'] ?? 1)));
        $lang = $this->mapLanguage($request->language);

        $securityCode = TelcellSigner::computeRequestCode(
            $creds['shop_key'],
            $creds['issuer'],
            $currency,
            $price,
            $productB64,
            $issuerIdB64,
            $validDays,
        );

        $fields = [
            'action' => 'PostInvoice',
            'issuer' => $creds['issuer'],
            'currency' => $currency,
            'price' => $price,
            'product' => $productB64,
            'issuer_id' => $issuerIdB64,
            'valid_days' => $validDays,
            'lang' => $lang,
            'security_code' => $securityCode,
        ];

        return CheckoutResponse::formPost(
            formAction: $creds['gateway_url'],
            formFields: $fields,
            gatewayOrderId: $request->gatewayOrderId,
            trtype: 'PostInvoice',
            raw: [
                'action' => $creds['gateway_url'],
                'fields' => $fields,
            ],
        );
    }

    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
    {
        $env = $this->resolveEnvironment();
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return TransactionResult::rejected(
                'Telcell Wallet credentials are not configured.',
                $payload,
                self::SLUG,
            );
        }

        // Browser redirect does not carry signed settlement fields.
        if ($context === 'return' && $this->extractField($payload, ['checksum']) === '') {
            $issuerId = $this->extractField($payload, ['issuer_id']);

            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Pending,
                gatewayOrderId: $issuerId,
                message: 'Waiting for Telcell Wallet payment confirmation.',
                raw: $payload,
                driver: self::SLUG,
            );
        }

        $required = ['invoice', 'issuer_id', 'status', 'checksum'];
        foreach ($required as $field) {
            if (! isset($payload[$field]) || ! is_scalar($payload[$field]) || trim((string) $payload[$field]) === '') {
                return TransactionResult::rejected(
                    sprintf('Missing required Telcell callback field: %s', $field),
                    $payload,
                    self::SLUG,
                );
            }
        }

        if (! TelcellSigner::verifyCallbackChecksum($payload, $creds['shop_key'])) {
            return TransactionResult::rejected(
                'Invalid Telcell callback checksum.',
                $payload,
                self::SLUG,
            );
        }

        $rawStatus = strtoupper(trim((string) $payload['status']));
        $invoice = trim((string) $payload['invoice']);
        $issuerId = trim((string) $payload['issuer_id']);
        $paymentId = $this->extractField($payload, ['payment_id']);
        $buyer = $this->extractField($payload, ['buyer']);
        $rawSum = isset($payload['sum']) && is_scalar($payload['sum'])
            ? str_replace([' ', ','], ['', '.'], trim((string) $payload['sum']))
            : '';
        $sum = ($rawSum !== '' && is_numeric($rawSum) && is_finite((float) $rawSum)) ? (float) $rawSum : null;

        $rawCurrency = $this->extractField($payload, ['currency']);
        $currency = $rawCurrency !== '' ? Currency::normalize($rawCurrency) : null;
        if ($rawCurrency !== '' && $currency === null) {
            return TransactionResult::rejected(
                sprintf('Unknown currency "%s" in Telcell callback.', $rawCurrency),
                $payload,
                self::SLUG,
            );
        }

        if ($rawStatus === 'PAID') {
            if ($sum === null || $sum <= 0) {
                return TransactionResult::rejected(
                    'Telcell PAID callback is missing a valid numeric payment amount (sum).',
                    $payload,
                    self::SLUG,
                );
            }
            if ($currency === null) {
                return TransactionResult::rejected(
                    'Telcell PAID callback is missing a valid currency.',
                    $payload,
                    self::SLUG,
                );
            }
            $status = TransactionStatus::Completed;
            $message = sprintf('Telcell invoice #%s paid (Payment ID: %s).', $invoice, $paymentId);
        } elseif ($rawStatus === 'NEW') {
            $status = TransactionStatus::Pending;
            $message = sprintf('Telcell invoice #%s created and awaiting payment.', $invoice);
        } elseif (in_array($rawStatus, ['CANCELLED', 'CANCELLED FOR REPEAT'], true)) {
            $status = TransactionStatus::Cancelled;
            $message = sprintf('Telcell invoice #%s status: %s.', $invoice, $rawStatus);
        } else {
            $status = TransactionStatus::Failed;
            $message = sprintf('Telcell invoice #%s status: %s.', $invoice, $rawStatus);
        }

        return new TransactionResult(
            verified: true,
            status: $status,
            gatewayOrderId: $issuerId,
            rrn: $paymentId,
            intRef: $invoice,
            responseCode: $rawStatus,
            amount: $sum,
            currency: $currency,
            cardMasked: $buyer !== '' ? 'Telcell ' . $buyer : '',
            message: $message,
            httpReply: 'OK',
            httpStatus: 200,
            raw: $payload,
            driver: self::SLUG,
        );
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        return TransactionResult::unsupported(
            'Telcell Wallet settles invoices immediately and does not use separate pre-auth capture.',
            self::SLUG,
        );
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        return TransactionResult::unsupported(
            'Telcell WEB v1 does not expose a refund API; process refunds via Telcell Business.',
            self::SLUG,
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        return TransactionResult::unsupported(
            'Telcell Wallet pushes invoice status updates via server Callback Link.',
            self::SLUG,
        );
    }

    /**
     * @return array{gateway_url: string, issuer: string, shop_key: string}
     */
    private function resolveCredentials(string $environment): array
    {
        $envConfig = isset($this->config[$environment]) && is_array($this->config[$environment])
            ? $this->config[$environment]
            : [];

        $gatewayUrl = trim((string) ($envConfig['gateway_url'] ?? self::DEFAULT_GATEWAY_URL));
        if ($gatewayUrl === '') {
            $gatewayUrl = self::DEFAULT_GATEWAY_URL;
        }

        return [
            'gateway_url' => $gatewayUrl,
            'issuer' => trim((string) ($envConfig['issuer'] ?? '')),
            'shop_key' => trim((string) ($envConfig['shop_key'] ?? '')),
        ];
    }

    private function mapLanguage(string $lang): string
    {
        $short = strtolower(substr(trim($lang), 0, 2));
        if ($short === 'hy' || $short === 'am') {
            return 'am';
        }
        if ($short === 'ru') {
            return 'ru';
        }

        return 'en';
    }
}
