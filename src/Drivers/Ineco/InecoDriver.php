<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Ineco;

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
 * Inecobank Payment Gateway (PG 1.0 / TSYS SmartVista REST v1.3) Driver.
 */
final class InecoDriver implements DriverInterface
{
    use MakesHttpRequests;

    public const SLUG = 'ineco';
    public const DEFAULT_BASE_URL = 'https://pg.inecoecom.am/payment/rest';

    private const SUPPORTED_CURRENCIES = ['AMD', 'USD', 'EUR', 'RUB'];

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
        return 'Inecobank (vPOS / PG)';
    }

    public function supportedCurrencies(): array
    {
        return self::SUPPORTED_CURRENCIES;
    }

    public function supportsPreAuth(): bool
    {
        return true;
    }

    public function supportsRefund(): bool
    {
        return true;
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
            && $creds['username'] !== ''
            && $creds['password'] !== '';
    }

    /**
     * Convert major units into Inecobank minor denomination string (e.g. 100.00 -> "10000").
     */
    public static function toMinorUnits(float $amount): string
    {
        return (string) (int) round($amount * 100);
    }

    /**
     * Enforce Inecobank's 24-character orderNumber limit while preserving trailing STAN digits.
     */
    public static function formatOrderNumber(string $gatewayOrderId): string
    {
        $raw = trim($gatewayOrderId);

        return strlen($raw) > 24 ? substr($raw, -24) : $raw;
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isValidHttpsBaseUrl($creds['base_url'])) {
            return CheckoutResponse::failure(
                'Inecobank base_url must be a valid https:// URL without userinfo, query, fragment, backslash, or control characters.',
                'invalid_base_url',
            );
        }

        if (! $this->isConfigured($env)) {
            return CheckoutResponse::failure(
                'Inecobank credentials are incomplete. Please check configuration.',
                'config_incomplete',
            );
        }

        $currencyIso = Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)
            ? Currency::toNumeric($request->currency)
            : null;

        if ($currencyIso === null) {
            return CheckoutResponse::failure(
                sprintf('Currency %s is not supported by Inecobank.', $request->currency),
                'unsupported_currency',
            );
        }

        if (! is_finite($request->amount) || $request->amount <= 0) {
            return CheckoutResponse::failure(
                'Payment amount must be greater than zero.',
                'invalid_amount',
            );
        }

        $isPreauth = ($this->config['transaction_mode'] ?? 'sale') === 'preauth';
        $endpoint = $isPreauth ? '/registerPreAuth.do' : '/register.do';
        $orderNumber = self::formatOrderNumber($request->gatewayOrderId);
        $timeout = max(60, min(7200, (int) ($this->config['session_timeout'] ?? 1200)));

        $body = [
            'userName' => $creds['username'],
            'password' => $creds['password'],
            'orderNumber' => $orderNumber,
            'amount' => self::toMinorUnits($request->amount),
            'currency' => $currencyIso,
            'returnUrl' => $request->returnUrl,
            'description' => mb_substr($this->sanitizeText($request->description), 0, 250, 'UTF-8'),
            'language' => $this->mapLanguage($request->language),
            'pageView' => 'DESKTOP',
            'sessionTimeoutSecs' => (string) $timeout,
        ];

        if ($request->customerEmail !== '') {
            $body['email'] = $request->customerEmail;
        }

        $resp = $this->postRequest($creds['base_url'] . $endpoint, $body);
        if (! $resp['ok']) {
            return CheckoutResponse::failure($resp['error'], 'http_error', $resp);
        }

        $data = $resp['data'];
        $errorCode = self::extractErrorCode($data);
        $errorMsg = self::extractErrorMessage($data);
        $pgId = isset($data['orderId']) ? trim((string) $data['orderId']) : '';
        $rawFormUrl = isset($data['formUrl']) ? (string) $data['formUrl'] : '';
        $formUrl = trim($rawFormUrl);

        if (($errorCode !== null && $errorCode !== '0') || $pgId === '' || $formUrl === '') {
            $msg = InecoErrors::formatMessage($errorCode ?? '', $errorMsg);

            return CheckoutResponse::failure(
                sprintf('Inecobank registration failed: %s', $msg !== '' ? $msg : 'Missing orderId or formUrl'),
                $errorCode ?? 'register_failed',
                $data,
            );
        }

        if (! $this->isValidHttpsRedirectUrl($rawFormUrl)) {
            return CheckoutResponse::failure(
                'Inecobank returned an invalid or non-HTTPS formUrl.',
                'invalid_redirect_url',
                $data,
            );
        }

        return CheckoutResponse::redirect(
            redirectUrl: $formUrl,
            gatewayOrderId: $orderNumber,
            intRef: $pgId,
            trtype: $isPreauth ? '0' : '1',
            raw: [
                'int_ref' => $pgId,
                'pg_order_id' => $pgId,
                'form_url' => $formUrl,
                'response' => $data,
            ],
        );
    }

    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
    {
        $env = $this->resolveEnvironment();
        if (! $this->isConfigured($env)) {
            return TransactionResult::rejected(
                'Inecobank credentials are incomplete.',
                $payload,
                self::SLUG,
            );
        }

        $pgOrderId = $this->extractField($payload, ['orderId', 'OrderId', 'mdOrder', 'paymentId']);
        $orderNumber = $this->extractField($payload, ['orderNumber', 'OrderNumber']);

        if ($pgOrderId === '' && $orderNumber === '') {
            return TransactionResult::rejected(
                'Missing Inecobank orderId / orderNumber in return payload.',
                $payload,
                self::SLUG,
            );
        }

        return $this->queryOrderStatus($pgOrderId, $orderNumber, $env);
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Inecobank credentials are incomplete.',
                driver: self::SLUG,
            );
        }

        $pgOrderId = $reference->intRef;
        if ($pgOrderId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Cannot capture: missing Inecobank orderId (intRef).',
                driver: self::SLUG,
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                intRef: $pgOrderId,
                message: 'Capture amount must be greater than zero.',
                driver: self::SLUG,
            );
        }

        $origAmount = $reference->amount ?? $amount;
        $isFull = abs($amount - $origAmount) < 0.01;
        $depositMinor = $isFull ? '0' : self::toMinorUnits($amount);

        $resp = $this->postRequest(
            $creds['base_url'] . '/deposit.do',
            [
                'userName' => $creds['username'],
                'password' => $creds['password'],
                'orderId' => $pgOrderId,
                'amount' => $depositMinor,
            ],
        );

        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $pgOrderId,
                message: $resp['error'],
                raw: $resp,
                driver: self::SLUG,
            );
        }

        $data = $resp['data'];
        $ec = self::extractErrorCode($data);
        $em = self::extractErrorMessage($data);
        // Fail closed when errorCode / ErrorCode is missing.
        $approved = $ec === '0';

        return new TransactionResult(
            verified: $approved,
            status: $approved ? TransactionStatus::Completed : TransactionStatus::Failed,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $pgOrderId,
            responseCode: $ec ?? '',
            amount: round($amount, 2),
            currency: Currency::normalize($reference->currency),
            message: $ec === null
                ? 'Inecobank deposit.do response is missing errorCode.'
                : InecoErrors::formatMessage($ec, $em),
            raw: $data,
            driver: self::SLUG,
        );
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Inecobank credentials are incomplete.',
                driver: self::SLUG,
            );
        }

        $pgOrderId = $reference->intRef;
        if ($pgOrderId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Cannot refund: missing Inecobank orderId (intRef).',
                driver: self::SLUG,
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                intRef: $pgOrderId,
                message: 'Refund amount must be greater than zero.',
                driver: self::SLUG,
            );
        }

        $isPreauth = $reference->status === TransactionStatus::Authorized;
        $endpoint = $isPreauth ? '/reverse.do' : '/refund.do';

        $resp = $this->postRequest(
            $creds['base_url'] . $endpoint,
            [
                'userName' => $creds['username'],
                'password' => $creds['password'],
                'orderId' => $pgOrderId,
                'amount' => self::toMinorUnits($amount),
            ],
        );

        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $pgOrderId,
                message: $resp['error'],
                raw: $resp,
                driver: self::SLUG,
            );
        }

        $data = $resp['data'];
        $ec = self::extractErrorCode($data);
        $em = self::extractErrorMessage($data);
        // Fail closed when errorCode / ErrorCode is missing.
        $approved = $ec === '0';
        $isPartial = $approved && ! $isPreauth && $reference->amount !== null && ($amount + 0.01) < $reference->amount;

        return new TransactionResult(
            verified: $approved,
            status: $approved
                ? ($isPartial ? TransactionStatus::PartiallyRefunded : TransactionStatus::Refunded)
                : TransactionStatus::Failed,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $pgOrderId,
            responseCode: $ec ?? '',
            amount: round($amount, 2),
            currency: Currency::normalize($reference->currency),
            message: $ec === null
                ? sprintf('Inecobank %s response is missing errorCode.', ltrim($endpoint, '/'))
                : InecoErrors::formatMessage($ec, $em),
            raw: $data,
            driver: self::SLUG,
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $pgOrderId = $reference->intRef;
        $orderNumber = $reference->gatewayOrderId;

        if ($pgOrderId === '' && $orderNumber === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Missing Inecobank orderId or orderNumber for status lookup.',
                driver: self::SLUG,
            );
        }

        return $this->queryOrderStatus($pgOrderId, $orderNumber, $env);
    }

    /**
     * Parse a getOrderStatusExtended.do response into a normalized TransactionResult.
     *
     * Security invariants:
     * - Fails closed when errorCode / ErrorCode is missing or non-zero.
     * - Fails closed when orderStatus / OrderStatus is missing.
     * - Fails closed when a non-empty currency code is unknown.
     * - Prefers paymentAmountInfo.depositedAmount (status 2) and approvedAmount (status 1).
     *
     * @param array<string, mixed> $data
     */
    public static function parseExtendedStatus(
        array $data,
        string $pgOrderId,
        string $fallbackOrderNumber = '',
    ): TransactionResult {
        $ec = self::extractErrorCode($data);
        $em = self::extractErrorMessage($data);
        $orderStatus = isset($data['orderStatus']) && is_numeric($data['orderStatus'])
            ? (int) $data['orderStatus']
            : (isset($data['OrderStatus']) && is_numeric($data['OrderStatus']) ? (int) $data['OrderStatus'] : -1);
        $actionCode = isset($data['actionCode']) ? (string) $data['actionCode'] : '';
        $actionDesc = isset($data['actionCodeDescription']) ? (string) $data['actionCodeDescription'] : '';
        $orderNumber = ! empty($data['orderNumber'])
            ? (string) $data['orderNumber']
            : (! empty($data['OrderNumber']) ? (string) $data['OrderNumber'] : $fallbackOrderNumber);
        $rrn = isset($data['authRefNum']) ? (string) $data['authRefNum'] : '';
        $cardInfo = isset($data['cardAuthInfo']) && is_array($data['cardAuthInfo'])
            ? $data['cardAuthInfo']
            : (isset($data['cardAuthinfo']) && is_array($data['cardAuthinfo']) ? $data['cardAuthinfo'] : []);
        $cardMasked = isset($cardInfo['pan']) ? (string) $cardInfo['pan'] : (isset($cardInfo['maskedPan']) ? (string) $cardInfo['maskedPan'] : '');
        $approval = isset($cardInfo['approvalCode']) ? (string) $cardInfo['approvalCode'] : '';

        // Fail closed when errorCode / ErrorCode is missing.
        if ($ec === null || $ec === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                actionCode: $actionCode,
                message: 'Inecobank status response is missing errorCode (fail closed).',
                raw: $data,
                driver: self::SLUG,
            );
        }

        if ($ec !== '0') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                actionCode: $actionCode,
                responseCode: $ec,
                message: InecoErrors::formatMessage($ec, $em, $actionDesc),
                raw: $data,
                driver: self::SLUG,
            );
        }

        if ($orderStatus < 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                message: 'Inecobank status response did not include an orderStatus field.',
                raw: $data,
                driver: self::SLUG,
            );
        }

        $amountInfo = isset($data['paymentAmountInfo']) && is_array($data['paymentAmountInfo'])
            ? $data['paymentAmountInfo']
            : [];

        if ($orderStatus === 2 && isset($amountInfo['depositedAmount']) && is_numeric($amountInfo['depositedAmount']) && (float) $amountInfo['depositedAmount'] > 0) {
            $rawAmount = $amountInfo['depositedAmount'];
        } elseif ($orderStatus === 1 && isset($amountInfo['approvedAmount']) && is_numeric($amountInfo['approvedAmount']) && (float) $amountInfo['approvedAmount'] > 0) {
            $rawAmount = $amountInfo['approvedAmount'];
        } else {
            $rawAmount = $data['amount'] ?? $data['Amount'] ?? null;
        }
        $amount = (is_numeric($rawAmount) && is_finite((float) $rawAmount)) ? round(((float) $rawAmount) / 100, 2) : null;

        $currencyRaw = isset($data['currency'])
            ? trim((string) $data['currency'])
            : (isset($data['currencyCode']) ? trim((string) $data['currencyCode']) : '');
        $currency = $currencyRaw !== '' ? Currency::normalize($currencyRaw) : null;
        if ($currencyRaw !== '' && $currency === null) {
            return TransactionResult::rejected(
                sprintf('Unknown currency "%s" in Inecobank status response.', $currencyRaw),
                $data,
                self::SLUG,
            );
        }

        $status = match ($orderStatus) {
            2 => TransactionStatus::Completed,
            1 => TransactionStatus::Authorized,
            4 => TransactionStatus::Refunded,
            3 => TransactionStatus::Cancelled,
            0, 5 => TransactionStatus::Pending,
            default => TransactionStatus::Failed,
        };

        $msg = InecoErrors::formatMessage(
            $ec,
            $em !== '' ? $em : InecoErrors::orderStatusLabel($orderStatus),
            $actionDesc,
        );

        return new TransactionResult(
            verified: true,
            status: $status,
            gatewayOrderId: $orderNumber,
            rrn: $rrn,
            intRef: $pgOrderId,
            approvalCode: $approval,
            actionCode: $actionCode,
            responseCode: (string) $orderStatus,
            amount: $amount,
            currency: $currency,
            cardMasked: $cardMasked,
            message: $msg,
            httpReply: 'OK',
            httpStatus: 200,
            raw: $data,
            driver: self::SLUG,
        );
    }

    private function queryOrderStatus(string $pgOrderId, string $orderNumber, string $environment): TransactionResult
    {
        $creds = $this->resolveCredentials($environment);
        if (! $this->isConfigured($environment)) {
            return TransactionResult::rejected(
                'Inecobank credentials are incomplete.',
                [],
                self::SLUG,
            );
        }

        $body = [
            'userName' => $creds['username'],
            'password' => $creds['password'],
        ];
        if ($pgOrderId !== '') {
            $body['orderId'] = $pgOrderId;
        } else {
            $body['orderNumber'] = $orderNumber;
        }

        $resp = $this->postRequest($creds['base_url'] . '/getOrderStatusExtended.do', $body);
        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                message: $resp['error'],
                raw: $resp,
                driver: self::SLUG,
            );
        }

        return self::parseExtendedStatus($resp['data'], $pgOrderId, $orderNumber);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{ok: bool, error: string, data: array<string, mixed>}
     */
    private function postRequest(string $url, array $body): array
    {
        if (! $this->isValidHttpsBaseUrl($url)) {
            return [
                'ok' => false,
                'error' => 'Invalid Inecobank endpoint URL: must be a valid https:// URL.',
                'data' => [],
            ];
        }

        $format = (($this->config['request_format'] ?? 'json') === 'form') ? 'form' : 'json';

        try {
            $pending = $this->newSecureHttpRequest()->acceptJson();
            $response = $format === 'form'
                ? $pending->asForm()->post($url, $body)
                : $pending->asJson()->post($url, $body);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => sprintf('Could not connect to Inecobank: %s', PayloadRedactor::redactString($e->getMessage())),
                'data' => [],
            ];
        }

        $httpCode = $response->status();
        $decoded = $response->json();

        if ($httpCode < 200 || $httpCode >= 300 || ! is_array($decoded)) {
            return [
                'ok' => false,
                'error' => sprintf('Unexpected Inecobank response (HTTP %d).', $httpCode),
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
     * @param array<string, mixed> $data
     */
    private static function extractErrorCode(array $data): ?string
    {
        if (array_key_exists('errorCode', $data) && is_scalar($data['errorCode']) && trim((string) $data['errorCode']) !== '') {
            return trim((string) $data['errorCode']);
        }
        if (array_key_exists('ErrorCode', $data) && is_scalar($data['ErrorCode']) && trim((string) $data['ErrorCode']) !== '') {
            return trim((string) $data['ErrorCode']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function extractErrorMessage(array $data): string
    {
        if (isset($data['errorMessage']) && is_scalar($data['errorMessage'])) {
            return (string) $data['errorMessage'];
        }
        if (isset($data['ErrorMessage']) && is_scalar($data['ErrorMessage'])) {
            return (string) $data['ErrorMessage'];
        }

        return '';
    }

    /**
     * @return array{base_url: string, username: string, password: string}
     */
    private function resolveCredentials(string $environment): array
    {
        $envConfig = isset($this->config[$environment]) && is_array($this->config[$environment])
            ? $this->config[$environment]
            : [];

        $rawBaseUrl = array_key_exists('base_url', $envConfig) ? (string) $envConfig['base_url'] : self::DEFAULT_BASE_URL;
        $baseUrl = trim($rawBaseUrl, ' ');
        if ($baseUrl === '') {
            $baseUrl = self::DEFAULT_BASE_URL;
        }

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'username' => trim((string) ($envConfig['username'] ?? '')),
            'password' => trim((string) ($envConfig['password'] ?? '')),
        ];
    }

    private function mapLanguage(string $lang): string
    {
        $short = strtolower(substr(trim($lang), 0, 2));
        if ($short === 'hy' || $short === 'am') {
            return 'hy';
        }
        if ($short === 'ru') {
            return 'ru';
        }

        return 'en';
    }
}
