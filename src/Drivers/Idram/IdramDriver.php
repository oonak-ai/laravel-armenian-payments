<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Idram;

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
 * Idram Wallet & Rocket Line Payment Driver (Official Idram Merchant API).
 */
final class IdramDriver implements DriverInterface
{
    use MakesHttpRequests;

    public const SLUG = 'idram';
    public const DEFAULT_GATEWAY_URL = 'https://banking.idram.am/Payment/GetPayment';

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
        return 'Idram Wallet & Rocket Line';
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
            && $creds['rec_account'] !== ''
            && $creds['secret_key'] !== '';
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return CheckoutResponse::failure(
                'Idram credentials are incomplete. Please check configuration.',
                'config_incomplete',
            );
        }

        if (! Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)) {
            return CheckoutResponse::failure(
                'Idram only supports AMD currency.',
                'unsupported_currency',
            );
        }

        if (! is_finite($request->amount) || $request->amount <= 0) {
            return CheckoutResponse::failure(
                'Payment amount must be greater than zero.',
                'invalid_amount',
            );
        }

        $amountStr = Currency::formatDecimal($request->amount, 2);
        $fields = [
            'EDP_LANGUAGE' => $this->mapLanguage($request->language),
            'EDP_REC_ACCOUNT' => $creds['rec_account'],
            'EDP_DESCRIPTION' => mb_substr($this->sanitizeText($request->description), 0, 200, 'UTF-8'),
            'EDP_AMOUNT' => $amountStr,
            'EDP_BILL_NO' => $request->gatewayOrderId,
        ];

        if ($creds['email'] !== '') {
            $fields['EDP_EMAIL'] = $creds['email'];
        }

        if ($request->orderId !== '') {
            $fields['order_id'] = $request->orderId;
        }

        return CheckoutResponse::formPost(
            formAction: $creds['gateway_url'],
            formFields: $fields,
            gatewayOrderId: $request->gatewayOrderId,
            trtype: 'idram_web',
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
                'Idram credentials are not configured.',
                $payload,
                self::SLUG,
            );
        }

        // Browser return (SUCCESS_URL / FAIL_URL) is unsigned: never settle from browser params.
        if ($context === 'return') {
            $billNo = $this->extractField($payload, ['EDP_BILL_NO']);
            $statusParam = strtolower($this->extractField($payload, ['status']));

            if ($statusParam === 'fail') {
                return new TransactionResult(
                    verified: false,
                    status: TransactionStatus::Failed,
                    gatewayOrderId: $billNo,
                    message: 'Idram payment was cancelled or declined.',
                    raw: $payload,
                    driver: self::SLUG,
                );
            }

            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Pending,
                gatewayOrderId: $billNo,
                message: 'Waiting for Idram server payment confirmation.',
                raw: $payload,
                driver: self::SLUG,
            );
        }

        // Step (a): Preliminary order authenticity check (EDP_PRECHECK=YES).
        if (isset($payload['EDP_PRECHECK']) && is_scalar($payload['EDP_PRECHECK']) && strtoupper(trim((string) $payload['EDP_PRECHECK'])) === 'YES') {
            $billNo = $this->extractField($payload, ['EDP_BILL_NO']);
            $recAccount = $this->extractField($payload, ['EDP_REC_ACCOUNT']);
            $amountRaw = $this->extractField($payload, ['EDP_AMOUNT']);

            if ($billNo === '' || $recAccount === '' || $amountRaw === '' || ! is_numeric($amountRaw) || ! is_finite((float) $amountRaw) || (float) $amountRaw <= 0) {
                return TransactionResult::rejected(
                    'Incomplete or invalid Idram EDP_PRECHECK parameters.',
                    $payload,
                    self::SLUG,
                );
            }

            if (! hash_equals($creds['rec_account'], $recAccount)) {
                return TransactionResult::rejected(
                    'Idram EDP_REC_ACCOUNT mismatch.',
                    $payload,
                    self::SLUG,
                );
            }

            return new TransactionResult(
                verified: true,
                status: TransactionStatus::PrecheckOk,
                gatewayOrderId: $billNo,
                amount: (float) $amountRaw,
                currency: 'AMD',
                message: 'Idram pre-check validated.',
                httpReply: 'OK',
                httpStatus: 200,
                raw: $payload,
                driver: self::SLUG,
            );
        }

        // Step (b): Signed payment confirmation.
        $required = [
            'EDP_BILL_NO',
            'EDP_REC_ACCOUNT',
            'EDP_PAYER_ACCOUNT',
            'EDP_AMOUNT',
            'EDP_TRANS_ID',
            'EDP_TRANS_DATE',
            'EDP_CHECKSUM',
        ];
        foreach ($required as $field) {
            if (! isset($payload[$field]) || ! is_scalar($payload[$field]) || trim((string) $payload[$field]) === '') {
                return TransactionResult::rejected(
                    sprintf('Missing required Idram confirmation field: %s', $field),
                    $payload,
                    self::SLUG,
                );
            }
        }

        $recAccount = trim((string) $payload['EDP_REC_ACCOUNT']);
        if (! hash_equals($creds['rec_account'], $recAccount)) {
            return TransactionResult::rejected(
                'Idram EDP_REC_ACCOUNT mismatch.',
                $payload,
                self::SLUG,
            );
        }

        $amountRaw = trim((string) $payload['EDP_AMOUNT']);
        if (! is_numeric($amountRaw) || ! is_finite((float) $amountRaw) || (float) $amountRaw <= 0) {
            return TransactionResult::rejected(
                'Invalid Idram EDP_AMOUNT value.',
                $payload,
                self::SLUG,
            );
        }

        if (! IdramSigner::verifyChecksum($payload, $creds['rec_account'], $creds['secret_key'])) {
            return TransactionResult::rejected(
                'Invalid Idram EDP_CHECKSUM signature.',
                $payload,
                self::SLUG,
            );
        }

        $transId = trim((string) $payload['EDP_TRANS_ID']);
        $payerAccount = trim((string) $payload['EDP_PAYER_ACCOUNT']);

        return new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            gatewayOrderId: trim((string) $payload['EDP_BILL_NO']),
            rrn: $transId,
            intRef: $payerAccount,
            responseCode: '00',
            amount: (float) $amountRaw,
            currency: 'AMD',
            cardMasked: 'Idram #' . $payerAccount,
            message: sprintf('Idram payment confirmed (Trans ID: %s).', $transId),
            httpReply: 'OK',
            httpStatus: 200,
            raw: $payload,
            driver: self::SLUG,
        );
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        return TransactionResult::unsupported(
            'Idram settles payments immediately and does not use separate pre-auth capture.',
            self::SLUG,
        );
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        return TransactionResult::unsupported(
            'Idram Merchant API does not expose an automated refund endpoint; process refunds via your Idram merchant portal.',
            self::SLUG,
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        return TransactionResult::unsupported(
            'Idram pushes payment status via RESULT_URL callbacks.',
            self::SLUG,
        );
    }

    /**
     * @return array{gateway_url: string, rec_account: string, secret_key: string, email: string}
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
            'rec_account' => trim((string) ($envConfig['rec_account'] ?? '')),
            'secret_key' => trim((string) ($envConfig['secret_key'] ?? '')),
            'email' => trim((string) ($envConfig['email'] ?? '')),
        ];
    }

    private function mapLanguage(string $lang): string
    {
        $short = strtolower(substr(trim($lang), 0, 2));
        if ($short === 'hy' || $short === 'am') {
            return 'AM';
        }
        if ($short === 'ru') {
            return 'RU';
        }

        return 'EN';
    }
}
