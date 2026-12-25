<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\ArcaIpay;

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
 * Universal Armenian Card CJSC BPC IPay (Merchant Manual 1.55.1.0) base driver.
 *
 * Shared by AraratBank, Converse Bank, and ArmEconomBank.
 */
abstract class AbstractArcaIpayDriver implements DriverInterface
{
    use MakesHttpRequests;

    public const DEFAULT_TEST_BASE_URL = 'https://ipaytest.arca.am:8445/payment/rest';
    public const DEFAULT_LIVE_BASE_URL = 'https://ipay.arca.am/payment/rest';

    protected const SUPPORTED_CURRENCIES = ['AMD', 'USD', 'EUR', 'RUB'];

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
        $creds = $this->resolveCredentials($this->resolveEnvironment($environment), 'AMD');

        return $creds['base_url'] !== ''
            && $this->isValidHttpsBaseUrl($creds['base_url'])
            && $creds['username'] !== ''
            && $creds['password'] !== '';
    }

    public static function toMinorUnits(float $amount): string
    {
        return (string) (int) round($amount * 100);
    }

    protected function defaultTestBaseUrl(): string
    {
        return self::DEFAULT_TEST_BASE_URL;
    }

    protected function defaultLiveBaseUrl(): string
    {
        return self::DEFAULT_LIVE_BASE_URL;
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $currencyAlpha = Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)
            ? Currency::normalize($request->currency)
            : null;
        $currencyIso = $currencyAlpha !== null ? Currency::toNumeric($currencyAlpha) : null;

        if ($currencyAlpha === null || $currencyIso === null) {
            return CheckoutResponse::failure(
                sprintf('Currency %s is not supported by %s.', $request->currency, $this->name()),
                'unsupported_currency',
            );
        }

        $creds = $this->resolveCredentials($env, $currencyAlpha);
        if (! $this->isValidHttpsBaseUrl($creds['base_url'])) {
            return CheckoutResponse::failure(
                sprintf('%s base_url must be a valid https:// URL without userinfo, query, fragment, backslash, or control characters.', $this->name()),
                'invalid_base_url',
            );
        }
        if ($creds['username'] === '' || $creds['password'] === '') {
            return CheckoutResponse::failure(
                sprintf('%s credentials are incomplete. Please check configuration.', $this->name()),
                'config_incomplete',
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
        $rawOrderNumber = $request->gatewayOrderId;
        $orderNumber = strlen($rawOrderNumber) > 32 ? substr($rawOrderNumber, -32) : $rawOrderNumber;
        $timeout = max(60, min(7200, (int) ($this->config['session_timeout'] ?? 1200)));

        $params = [
            'userName' => $creds['username'],
            'password' => $creds['password'],
            'orderNumber' => $orderNumber,
            'amount' => self::toMinorUnits($request->amount),
            'currency' => $currencyIso,
            'returnUrl' => $request->returnUrl,
            'failUrl' => $this->appendQueryParams($request->returnUrl, ['status' => 'fail']),
            'description' => mb_substr($this->sanitizeText($request->description), 0, 250, 'UTF-8'),
            'language' => $this->mapLanguage($request->language),
            'pageView' => 'DESKTOP',
            'sessionTimeoutSecs' => (string) $timeout,
        ];

        if ((bool) ($this->config['force_3ds2'] ?? true)) {
            $params['jsonParams'] = json_encode(['FORCE_3DS2' => 'true']);
        }

        $resp = $this->postForm($creds['base_url'] . $endpoint, $params);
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
            $msg = ArcaIpayErrors::formatMessage($errorCode ?? '', $errorMsg);

            return CheckoutResponse::failure(
                sprintf('%s order registration failed: %s', $this->name(), $msg !== '' ? $msg : 'Missing orderId or formUrl'),
                $errorCode ?? 'register_failed',
                $data,
            );
        }

        if (! $this->isValidHttpsRedirectUrl($rawFormUrl)) {
            return CheckoutResponse::failure(
                sprintf('%s returned an invalid or non-HTTPS formUrl.', $this->name()),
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
        $currencyRaw = $this->extractField($payload, ['currency', 'Currency']);
        $currency = 'AMD';
        if ($currencyRaw !== '') {
            $normalized = Currency::normalize($currencyRaw);
            if ($normalized === null || ! in_array($normalized, self::SUPPORTED_CURRENCIES, true)) {
                return TransactionResult::rejected(
                    sprintf('Unknown or unsupported currency "%s" in %s callback.', $currencyRaw, $this->name()),
                    $payload,
                    $this->slug(),
                );
            }
            $currency = $normalized;
        }

        $creds = $this->resolveCredentials($env, $currency);
        if ($creds['base_url'] === '' || $creds['username'] === '' || $creds['password'] === '') {
            return TransactionResult::rejected(
                sprintf('%s credentials are incomplete.', $this->name()),
                $payload,
                $this->slug(),
            );
        }

        $pgOrderId = $this->extractField($payload, ['orderId', 'OrderId', 'mdOrder']);
        $orderNumber = $this->extractField($payload, ['orderNumber', 'OrderNumber']);

        if ($pgOrderId === '' && $orderNumber === '') {
            return TransactionResult::rejected(
                sprintf('Missing %s orderId / orderNumber in return payload.', $this->name()),
                $payload,
                $this->slug(),
            );
        }

        return $this->queryOrderStatus($pgOrderId, $orderNumber, $env, $currency);
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $currency = Currency::normalize($reference->currency);
        if ($currency === null || ! in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $reference->intRef,
                message: sprintf('Unsupported or unknown currency "%s" for %s capture.', $reference->currency, $this->name()),
                driver: $this->slug(),
            );
        }

        $creds = $this->resolveCredentials($env, $currency);

        if ($creds['base_url'] === '' || $creds['username'] === '' || $creds['password'] === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: sprintf('%s credentials are incomplete.', $this->name()),
                driver: $this->slug(),
            );
        }

        $pgOrderId = $reference->intRef;
        if ($pgOrderId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Cannot capture: missing IPay orderId (intRef).',
                driver: $this->slug(),
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                intRef: $pgOrderId,
                message: 'Capture amount must be greater than zero.',
                driver: $this->slug(),
            );
        }

        $origAmount = $reference->amount ?? $amount;
        $depositMinor = abs($amount - $origAmount) < 0.01 ? '0' : self::toMinorUnits($amount);

        $resp = $this->postForm(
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
                driver: $this->slug(),
            );
        }

        $data = $resp['data'];
        $ec = self::extractErrorCode($data);
        $em = self::extractErrorMessage($data);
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
                ? 'BPC IPay deposit.do response is missing errorCode.'
                : ArcaIpayErrors::formatMessage($ec, $em),
            raw: $data,
            driver: $this->slug(),
        );
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $currency = Currency::normalize($reference->currency);
        if ($currency === null || ! in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $reference->intRef,
                message: sprintf('Unsupported or unknown currency "%s" for %s refund.', $reference->currency, $this->name()),
                driver: $this->slug(),
            );
        }

        $creds = $this->resolveCredentials($env, $currency);

        if ($creds['base_url'] === '' || $creds['username'] === '' || $creds['password'] === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: sprintf('%s credentials are incomplete.', $this->name()),
                driver: $this->slug(),
            );
        }

        $pgOrderId = $reference->intRef;
        if ($pgOrderId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Cannot refund: missing IPay orderId (intRef).',
                driver: $this->slug(),
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                intRef: $pgOrderId,
                message: 'Refund amount must be greater than zero.',
                driver: $this->slug(),
            );
        }

        $isPreauth = $reference->status === TransactionStatus::Authorized;
        $endpoint = $isPreauth ? '/reverse.do' : '/refund.do';
        $params = [
            'userName' => $creds['username'],
            'password' => $creds['password'],
            'orderId' => $pgOrderId,
        ];
        if (! $isPreauth) {
            $params['amount'] = self::toMinorUnits($amount);
        }

        $resp = $this->postForm($creds['base_url'] . $endpoint, $params);
        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $pgOrderId,
                message: $resp['error'],
                raw: $resp,
                driver: $this->slug(),
            );
        }

        $data = $resp['data'];
        $ec = self::extractErrorCode($data);
        $em = self::extractErrorMessage($data);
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
                ? sprintf('BPC IPay %s response is missing errorCode.', ltrim($endpoint, '/'))
                : ArcaIpayErrors::formatMessage($ec, $em),
            raw: $data,
            driver: $this->slug(),
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $currency = Currency::normalize($reference->currency);
        if ($currency === null || ! in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $reference->intRef,
                message: sprintf('Unsupported or unknown currency "%s" for %s status check.', $reference->currency, $this->name()),
                driver: $this->slug(),
            );
        }

        $pgOrderId = $reference->intRef;
        $orderNumber = $reference->gatewayOrderId;

        if ($pgOrderId === '' && $orderNumber === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Missing IPay orderId or orderNumber for status lookup.',
                driver: $this->slug(),
            );
        }

        return $this->queryOrderStatus($pgOrderId, $orderNumber, $env, $currency);
    }

    /**
     * Parse a BPC IPay getOrderStatusExtended.do response into a normalized TransactionResult.
     *
     * Security invariants:
     * - Fails closed when errorCode / ErrorCode is missing or non-zero.
     * - Fails closed when orderStatus / OrderStatus is missing.
     * - Fails closed when a non-empty currency code is unknown.
     *
     * @param array<string, mixed> $data
     */
    public static function parseOrderStatus(
        array $data,
        string $pgOrderId,
        string $fallbackOrderNumber = '',
        string $driverSlug = 'arca-ipay',
    ): TransactionResult {
        $ec = self::extractErrorCode($data);
        $em = self::extractErrorMessage($data);
        $orderStatus = isset($data['orderStatus']) && is_numeric($data['orderStatus'])
            ? (int) $data['orderStatus']
            : (isset($data['OrderStatus']) && is_numeric($data['OrderStatus']) ? (int) $data['OrderStatus'] : -1);
        $actionCode = isset($data['actionCode'])
            ? (string) $data['actionCode']
            : (isset($data['SvfeResponse']) ? (string) $data['SvfeResponse'] : '');
        $actionDesc = isset($data['actionCodeDescription']) ? (string) $data['actionCodeDescription'] : '';
        $orderNumber = ! empty($data['orderNumber'])
            ? (string) $data['orderNumber']
            : (! empty($data['OrderNumber']) ? (string) $data['OrderNumber'] : $fallbackOrderNumber);
        $rrn = isset($data['authRefNum']) ? (string) $data['authRefNum'] : '';
        $cardInfo = isset($data['cardAuthInfo']) && is_array($data['cardAuthInfo']) ? $data['cardAuthInfo'] : [];
        $cardMasked = isset($cardInfo['pan'])
            ? (string) $cardInfo['pan']
            : (isset($cardInfo['maskedPan']) ? (string) $cardInfo['maskedPan'] : (isset($data['Pan']) ? (string) $data['Pan'] : ''));
        $approval = isset($cardInfo['approvalCode'])
            ? (string) $cardInfo['approvalCode']
            : (isset($data['approvalCode']) ? (string) $data['approvalCode'] : '');

        if ($ec === null || $ec === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                actionCode: $actionCode,
                message: 'BPC IPay status response is missing errorCode (fail closed).',
                raw: $data,
                driver: $driverSlug,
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
                message: ArcaIpayErrors::formatMessage($ec, $em, $actionCode, $actionDesc),
                raw: $data,
                driver: $driverSlug,
            );
        }

        if ($orderStatus < 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                message: 'BPC IPay status response did not include an orderStatus field.',
                raw: $data,
                driver: $driverSlug,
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
                sprintf('Unknown currency "%s" in BPC IPay status response.', $currencyRaw),
                $data,
                $driverSlug,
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

        $msg = ArcaIpayErrors::formatMessage(
            $ec,
            $em !== '' ? $em : ArcaIpayErrors::orderStatusLabel($orderStatus),
            $actionCode,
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
            driver: $driverSlug,
        );
    }

    protected function queryOrderStatus(
        string $pgOrderId,
        string $orderNumber,
        string $environment,
        string $currency = 'AMD',
    ): TransactionResult {
        $creds = $this->resolveCredentials($environment, $currency);
        if ($creds['base_url'] === '' || $creds['username'] === '' || $creds['password'] === '') {
            return TransactionResult::rejected(
                sprintf('%s credentials are incomplete.', $this->name()),
                [],
                $this->slug(),
            );
        }

        $params = [
            'userName' => $creds['username'],
            'password' => $creds['password'],
        ];
        if ($pgOrderId !== '') {
            $params['orderId'] = $pgOrderId;
        } else {
            $params['orderNumber'] = $orderNumber;
        }

        $resp = $this->postForm($creds['base_url'] . '/getOrderStatusExtended.do', $params);
        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderNumber,
                intRef: $pgOrderId,
                message: $resp['error'],
                raw: $resp,
                driver: $this->slug(),
            );
        }

        return self::parseOrderStatus($resp['data'], $pgOrderId, $orderNumber, $this->slug());
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{ok: bool, error: string, data: array<string, mixed>}
     */
    protected function postForm(string $url, array $params): array
    {
        if (! $this->isValidHttpsBaseUrl($url)) {
            return [
                'ok' => false,
                'error' => sprintf('Invalid %s endpoint URL: must be a valid https:// URL.', $this->name()),
                'data' => [],
            ];
        }

        try {
            $response = $this->newSecureHttpRequest()
                ->accept('application/json, text/plain, */*')
                ->asForm()
                ->post($url, $params);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => sprintf('Could not connect to %s: %s', $this->name(), PayloadRedactor::redactString($e->getMessage())),
                'data' => [],
            ];
        }

        $httpCode = $response->status();
        $decoded = $response->json();

        if ($httpCode < 200 || $httpCode >= 300 || ! is_array($decoded)) {
            return [
                'ok' => false,
                'error' => sprintf('Unexpected %s response (HTTP %d).', $this->name(), $httpCode),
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
     * Resolve credentials for the given environment and currency (supports live per-currency terminals).
     *
     * @return array{base_url: string, username: string, password: string}
     */
    protected function resolveCredentials(string $environment, string $currency = 'AMD'): array
    {
        $envConfig = isset($this->config[$environment]) && is_array($this->config[$environment])
            ? $this->config[$environment]
            : [];

        $defaultBase = $environment === 'live' ? $this->defaultLiveBaseUrl() : $this->defaultTestBaseUrl();
        $rawBaseUrl = array_key_exists('base_url', $envConfig) ? (string) $envConfig['base_url'] : $defaultBase;
        $baseUrl = trim($rawBaseUrl, ' ');
        if ($baseUrl === '') {
            $baseUrl = $defaultBase;
        }

        $username = trim((string) ($envConfig['username'] ?? ''));
        $password = trim((string) ($envConfig['password'] ?? ''));

        $curLower = strtolower(trim($currency));
        if ($environment === 'live' && in_array($curLower, ['usd', 'eur', 'rub'], true)) {
            $curUser = trim((string) ($envConfig[$curLower . '_username'] ?? ''));
            $curPass = trim((string) ($envConfig[$curLower . '_password'] ?? ''));
            if (($curUser !== '') !== ($curPass !== '')) {
                return [
                    'base_url' => rtrim($baseUrl, '/'),
                    'username' => '',
                    'password' => '',
                ];
            }
            if ($curUser !== '' && $curPass !== '') {
                $username = $curUser;
                $password = $curPass;
            }
        }

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    protected static function extractErrorCode(array $data): ?string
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
    protected static function extractErrorMessage(array $data): string
    {
        if (isset($data['errorMessage']) && is_scalar($data['errorMessage'])) {
            return (string) $data['errorMessage'];
        }
        if (isset($data['ErrorMessage']) && is_scalar($data['ErrorMessage'])) {
            return (string) $data['ErrorMessage'];
        }

        return '';
    }

    protected function mapLanguage(string $lang): string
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
