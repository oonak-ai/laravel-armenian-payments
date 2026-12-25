<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\FastShift;

use Illuminate\Http\Client\Factory as HttpFactory;
use OonaTools\ArmenianPayments\Contracts\DriverInterface;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Drivers\Concerns\MakesHttpRequests;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Support\Currency;
use OonaTools\ArmenianPayments\Support\PayloadRedactor;
use Throwable;

/**
 * FastShift Wallet REST Payment Driver.
 */
final class FastShiftDriver implements DriverInterface
{
    use MakesHttpRequests;

    public const SLUG = 'fastshift';
    public const DEFAULT_TEST_BASE_URL = 'https://test-merchants.fastshift.am/api/en';
    public const DEFAULT_LIVE_BASE_URL = 'https://merchants.fastshift.am/api/en';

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
        return 'FastShift Wallet';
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
        return true;
    }

    public function isConfigured(?string $environment = null): bool
    {
        $creds = $this->resolveCredentials($this->resolveEnvironment($environment));

        return $creds['base_url'] !== ''
            && $this->isValidHttpsBaseUrl($creds['base_url'])
            && self::isValidBearerToken($creds['bearer_token']);
    }

    public static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isValidHttpsBaseUrl($creds['base_url'])) {
            return CheckoutResponse::failure(
                'FastShift base_url must be a valid https:// URL without userinfo, query, fragment, backslash, or control characters.',
                'invalid_base_url',
            );
        }

        if (! self::isValidBearerToken($creds['bearer_token'])) {
            return CheckoutResponse::failure(
                'FastShift bearer_token is missing or contains invalid control characters.',
                'config_incomplete',
            );
        }

        if (! Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)) {
            return CheckoutResponse::failure(
                'FastShift only supports AMD currency.',
                'unsupported_currency',
            );
        }

        if (! is_finite($request->amount) || $request->amount <= 0) {
            return CheckoutResponse::failure(
                'Payment amount must be greater than zero.',
                'invalid_amount',
            );
        }

        $rawGatewayOrderId = $request->gatewayOrderId;
        if (
            $rawGatewayOrderId !== ''
            && (
                preg_match('/[\x00-\x1F\x7F]/', $rawGatewayOrderId) === 1
                || str_contains($rawGatewayOrderId, '.')
                || str_contains($rawGatewayOrderId, '/')
                || str_contains($rawGatewayOrderId, '\\')
            )
        ) {
            return CheckoutResponse::failure(
                'Invalid FastShift order_number.',
                'invalid_order_number',
            );
        }

        $orderGuid = self::isUuid($rawGatewayOrderId)
            ? $rawGatewayOrderId
            : self::generateUuidV4();

        $body = [
            'order_number' => $orderGuid,
            'amount' => (int) round($request->amount),
            'description' => mb_substr($this->sanitizeText($request->description), 0, 200, 'UTF-8'),
            'callback_url' => $request->returnUrl,
        ];

        $resp = $this->httpRequest('POST', $creds['base_url'] . '/vpos/order/register', $creds['bearer_token'], $body);
        if (! $resp['ok']) {
            return CheckoutResponse::failure($resp['error'], 'http_error', $resp);
        }

        $data = $resp['data'];
        $apiStatus = isset($data['status']) ? strtoupper((string) $data['status']) : '';
        $rawRedirectUrl = isset($data['data']['redirect_url']) ? (string) $data['data']['redirect_url'] : '';
        $redirectUrl = trim($rawRedirectUrl);
        $returnedNum = isset($data['data']['order']['order_number'])
            ? trim((string) $data['data']['order']['order_number'])
            : $orderGuid;

        if ($apiStatus !== 'OK' || $redirectUrl === '') {
            $errDetail = isset($data['errors'])
                ? (string) json_encode($data['errors'])
                : (isset($data['message']) ? (string) $data['message'] : 'Unknown error');

            return CheckoutResponse::failure(
                sprintf('FastShift order registration failed: %s', $errDetail),
                'register_failed',
                $data,
            );
        }

        if (! $this->isValidHttpsRedirectUrl($rawRedirectUrl)) {
            return CheckoutResponse::failure(
                'FastShift returned an invalid or non-HTTPS redirect_url.',
                'invalid_redirect_url',
                $data,
            );
        }

        return CheckoutResponse::redirect(
            redirectUrl: $redirectUrl,
            gatewayOrderId: $returnedNum,
            intRef: $returnedNum,
            raw: [
                'int_ref' => $returnedNum,
                'order_number' => $returnedNum,
                'redirect_url' => $redirectUrl,
                'response' => $data,
            ],
        );
    }

    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
    {
        $env = $this->resolveEnvironment();
        if (! $this->isConfigured($env)) {
            return TransactionResult::rejected(
                'FastShift credentials are not configured.',
                $payload,
                self::SLUG,
            );
        }

        $rawOrderNumber = '';
        foreach (['order_number', 'orderNumber'] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                $rawOrderNumber = (string) $payload[$key];
                if ($rawOrderNumber !== '') {
                    break;
                }
            }
        }
        if (trim($rawOrderNumber) === '' && preg_match('/[\x00-\x1F\x7F]/', $rawOrderNumber) !== 1) {
            return TransactionResult::rejected(
                'Missing FastShift order_number in callback payload.',
                $payload,
                self::SLUG,
            );
        }
        if (! self::isSafeOrderNumber($rawOrderNumber)) {
            return TransactionResult::rejected(
                'Invalid FastShift order_number format.',
                $payload,
                self::SLUG,
            );
        }

        return $this->queryOrderStatus($rawOrderNumber, $env);
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        return TransactionResult::unsupported(
            'FastShift settles wallet payments immediately and does not use separate pre-auth capture.',
            self::SLUG,
        );
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        return TransactionResult::unsupported(
            'FastShift Merchant API does not expose an automated refund endpoint; process refunds via your FastShift merchant cabinet.',
            self::SLUG,
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $orderNumber = $reference->intRef !== '' ? $reference->intRef : $reference->gatewayOrderId;

        if ($orderNumber === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Missing FastShift order_number for status lookup.',
                driver: self::SLUG,
            );
        }

        return $this->queryOrderStatus($orderNumber, $env);
    }

    /**
     * Parse FastShift /vpos/order/status/{order_number} response (supports nested data.order & flat data).
     *
     * @param array<string, mixed> $data
     */
    public static function parseStatusResponse(array $data, string $orderNumber): TransactionResult
    {
        $apiStatus = isset($data['status']) ? strtoupper(trim((string) $data['status'])) : '';

        if (isset($data['data']['order']) && is_array($data['data']['order'])) {
            $orderData = $data['data']['order'];
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $orderData = $data['data'];
        } else {
            $orderData = [];
        }

        $state = isset($orderData['status']) ? strtolower(trim((string) $orderData['status'])) : '';
        $rawAmount = isset($orderData['amount']) && is_scalar($orderData['amount'])
            ? str_replace([' ', ','], ['', '.'], trim((string) $orderData['amount']))
            : '';
        $amount = ($rawAmount !== '' && is_numeric($rawAmount) && is_finite((float) $rawAmount)) ? (float) $rawAmount : null;
        $txId = isset($orderData['id'])
            ? (string) $orderData['id']
            : (isset($orderData['transaction_id']) ? (string) $orderData['transaction_id'] : '');

        $rawCurrency = isset($orderData['currency']) && is_scalar($orderData['currency'])
            ? trim((string) $orderData['currency'])
            : '';
        if ($rawCurrency === '') {
            $currency = 'AMD';
        } else {
            $currency = Currency::normalize($rawCurrency);
            if ($currency === null) {
                return TransactionResult::rejected(
                    sprintf('Unknown currency "%s" in FastShift status response.', $rawCurrency),
                    $data,
                    self::SLUG,
                );
            }
        }

        if ($apiStatus !== 'OK') {
            $err = isset($data['errors'])
                ? (string) json_encode($data['errors'])
                : (isset($data['message']) ? (string) $data['message'] : 'API error');

            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $orderNumber,
                responseCode: $apiStatus,
                message: sprintf('FastShift status check failed: %s', $err),
                raw: $data,
                driver: self::SLUG,
            );
        }

        if (! empty($orderData['order_number']) && ! hash_equals($orderNumber, trim((string) $orderData['order_number']))) {
            return TransactionResult::rejected(
                'FastShift order_number mismatch in status response.',
                $data,
                self::SLUG,
            );
        }

        if ($state === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $orderNumber,
                message: 'FastShift status response did not include an order status.',
                raw: $data,
                driver: self::SLUG,
            );
        }

        if (in_array($state, ['completed', 'paid', 'success', 'succeeded'], true)) {
            $status = TransactionStatus::Completed;
            $message = sprintf('FastShift payment completed (Order: %s).', $orderNumber);
        } elseif (in_array($state, ['pending', 'new', 'created', 'processing'], true)) {
            $status = TransactionStatus::Pending;
            $message = sprintf('FastShift payment status is %s.', $state);
        } elseif (in_array($state, ['cancelled', 'canceled'], true)) {
            $status = TransactionStatus::Cancelled;
            $message = sprintf('FastShift payment was cancelled (status: %s).', $state);
        } else {
            $status = TransactionStatus::Failed;
            $message = sprintf('FastShift payment did not complete (status: %s).', $state);
        }

        return new TransactionResult(
            verified: true,
            status: $status,
            gatewayOrderId: $orderNumber,
            rrn: $txId,
            intRef: $orderNumber,
            responseCode: $state,
            amount: $amount,
            currency: $currency,
            message: $message,
            httpReply: 'OK',
            httpStatus: 200,
            raw: $data,
            driver: self::SLUG,
        );
    }

    private function queryOrderStatus(string $orderNumber, string $environment): TransactionResult
    {
        if (! self::isSafeOrderNumber($orderNumber)) {
            return TransactionResult::rejected(
                'Invalid FastShift order_number format.',
                ['order_number' => $orderNumber],
                self::SLUG,
            );
        }

        $creds = $this->resolveCredentials($environment);
        if (! $this->isConfigured($environment)) {
            return TransactionResult::rejected(
                'FastShift credentials are incomplete.',
                [],
                self::SLUG,
            );
        }

        $resp = $this->httpRequest(
            'GET',
            $creds['base_url'] . '/vpos/order/status/' . rawurlencode($orderNumber),
            $creds['bearer_token'],
            null,
        );

        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $orderNumber,
                message: $resp['error'],
                raw: $resp,
                driver: self::SLUG,
            );
        }

        return self::parseStatusResponse($resp['data'], $orderNumber);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{ok: bool, error: string, data: array<string, mixed>}
     */
    private function httpRequest(string $method, string $url, string $bearerToken, ?array $body): array
    {
        try {
            $pending = $this->newSecureHttpRequest()
                ->acceptJson()
                ->withToken($bearerToken);

            $response = strtoupper($method) === 'GET'
                ? $pending->get($url)
                : $pending->asJson()->post($url, $body ?? []);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => sprintf('Could not connect to FastShift: %s', PayloadRedactor::redactString($e->getMessage())),
                'data' => [],
            ];
        }

        $httpCode = $response->status();
        $decoded = $response->json();

        if ($httpCode < 200 || $httpCode >= 300 || ! is_array($decoded)) {
            return [
                'ok' => false,
                'error' => sprintf('Unexpected FastShift response (HTTP %d).', $httpCode),
                'data' => [],
            ];
        }

        return [
            'ok' => true,
            'error' => '',
            'data' => $decoded,
        ];
    }

    /**
     * @return array{base_url: string, bearer_token: string}
     */
    private function resolveCredentials(string $environment): array
    {
        $envConfig = isset($this->config[$environment]) && is_array($this->config[$environment])
            ? $this->config[$environment]
            : [];

        $defaultBase = $environment === 'live' ? self::DEFAULT_LIVE_BASE_URL : self::DEFAULT_TEST_BASE_URL;
        $rawBaseUrl = array_key_exists('base_url', $envConfig) ? (string) $envConfig['base_url'] : $defaultBase;
        $baseUrl = trim($rawBaseUrl, ' ');
        if ($baseUrl === '') {
            $baseUrl = $defaultBase;
        }

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'bearer_token' => trim((string) ($envConfig['bearer_token'] ?? ''), ' '),
        ];
    }

    private static function isValidBearerToken(string $token): bool
    {
        return $token !== '' && preg_match('/[\x00-\x1F\x7F]/', $token) !== 1;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private static function isSafeOrderNumber(string $value): bool
    {
        if ($value === '' || strlen($value) > 128) {
            return false;
        }

        if (str_contains($value, '.') || str_contains($value, '/') || str_contains($value, '\\')) {
            return false;
        }

        if (preg_match('/[\s\x00-\x1F\x7F?#%]/', $value) === 1) {
            return false;
        }

        return true;
    }
}
