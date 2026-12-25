<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\AmeriaVpos;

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
 * Ameriabank vPOS 3.1 REST Payment Driver.
 */
final class AmeriaVposDriver implements DriverInterface
{
    use MakesHttpRequests;

    public const SLUG = 'ameria';

    public const DEFAULT_TEST_BASE_URL = 'https://servicestest.ameriabank.am/VPOS';
    public const DEFAULT_LIVE_BASE_URL = 'https://services.ameriabank.am/VPOS';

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
        return 'Ameriabank (vPOS 3.1)';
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
            && $creds['client_id'] !== ''
            && $creds['username'] !== ''
            && $creds['password'] !== '';
    }

    /**
     * Generate a 32-bit positive integer OrderID compliant with Ameriabank vPOS.
     */
    public static function buildVposOrderId(
        string|int $orderId,
        int $testOffset = 0,
        string $environment = 'test',
        ?int $unixTime = null,
    ): int {
        $digits = (string) preg_replace('/\D+/', '', (string) $orderId);
        $baseOrder = max(1, (int) $digits);
        $now = $unixTime ?? time();

        if ($environment === 'test' && $testOffset > 0) {
            $attemptSuffix = $now % 900;
            $candidate = $testOffset + (($baseOrder * 1000 + $attemptSuffix) % 90000);

            return min(2147483640, max(1, $candidate));
        }

        $suffix = $now % 1000;
        $candidate = ($baseOrder * 1000) + $suffix;
        if ($candidate > 2147483640) {
            $candidate = (($baseOrder % 2000000) * 1000) + $suffix;
        }

        return max(1, $candidate);
    }

    /**
     * Build an HMAC-SHA256 authenticated Opaque value binding orderId to vposOrderId.
     */
    public static function buildOpaque(string|int $orderId, int $vposOrderId, string $secret): string
    {
        $cleanOrder = trim((string) $orderId);
        $payload = $cleanOrder . ':' . $vposOrderId;
        $sig = substr(hash_hmac('sha256', $payload, $secret), 0, 16);

        return $payload . ':' . $sig;
    }

    /**
     * Verify an Opaque value returned by Ameriabank.
     */
    public static function verifyOpaque(string $opaque, string $secret): bool
    {
        if (trim($secret) === '') {
            return false;
        }

        $parts = explode(':', $opaque);
        if (count($parts) !== 3 || $parts[0] === '' || ! ctype_digit($parts[1])) {
            return false;
        }

        $expected = self::buildOpaque($parts[0], (int) $parts[1], $secret);

        return hash_equals($expected, $opaque);
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isValidHttpsBaseUrl($creds['base_url'])) {
            return CheckoutResponse::failure(
                'Ameriabank vPOS base_url must be a valid https:// URL without userinfo, query, fragment, backslash, or control characters.',
                'invalid_base_url',
            );
        }

        if (! $this->isConfigured($env)) {
            return CheckoutResponse::failure(
                'Ameriabank vPOS credentials are incomplete. Please check configuration.',
                'config_incomplete',
            );
        }

        $currencyIso = Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)
            ? Currency::toNumeric($request->currency)
            : null;

        if ($currencyIso === null) {
            return CheckoutResponse::failure(
                sprintf('Currency %s is not supported by Ameriabank vPOS.', $request->currency),
                'unsupported_currency',
            );
        }

        if (! is_finite($request->amount) || $request->amount <= 0) {
            return CheckoutResponse::failure(
                'Payment amount must be greater than zero.',
                'invalid_amount',
            );
        }

        $vposOrderId = self::buildVposOrderId(
            $request->gatewayOrderId,
            $creds['order_id_offset'],
            $env,
        );
        $opaque = self::buildOpaque($request->orderId, $vposOrderId, $creds['password']);
        $timeout = max(60, min(1200, (int) ($this->config['session_timeout'] ?? 1200)));
        $amount = round($request->amount, 2);

        $body = [
            'ClientID' => $creds['client_id'],
            'Username' => $creds['username'],
            'Password' => $creds['password'],
            'Currency' => $currencyIso,
            'Description' => mb_substr($this->sanitizeText($request->description), 0, 250, 'UTF-8'),
            'OrderID' => $vposOrderId,
            'Amount' => $amount,
            'BackURL' => $request->returnUrl,
            'Opaque' => $opaque,
            'Timeout' => $timeout,
        ];

        $resp = $this->postJson($creds['base_url'] . '/api/VPOS/InitPayment', $body);
        if (! $resp['ok']) {
            return CheckoutResponse::failure($resp['error'], 'http_error', $resp);
        }

        $data = $resp['data'];
        $responseCode = isset($data['ResponseCode']) ? (int) $data['ResponseCode'] : -1;
        $paymentId = isset($data['PaymentID']) ? trim((string) $data['PaymentID']) : '';
        $responseMsg = isset($data['ResponseMessage']) ? (string) $data['ResponseMessage'] : '';

        if ($responseCode !== 1 || $paymentId === '') {
            $msg = $responseMsg !== ''
                ? sprintf('Ameriabank InitPayment failed (code %s): %s', (string) $responseCode, $responseMsg)
                : sprintf('Ameriabank InitPayment failed with response code %s.', (string) $responseCode);

            return CheckoutResponse::failure($msg, (string) $responseCode, $data);
        }

        $lang = $this->mapLanguage($request->language);
        $redirectUrl = $this->appendQueryParams(
            $creds['base_url'] . '/Payments/Pay',
            [
                'id' => $paymentId,
                'lang' => $lang,
            ],
        );

        if (! $this->isValidHttpsRedirectUrl($redirectUrl)) {
            return CheckoutResponse::failure(
                'Ameriabank vPOS generated an invalid or non-HTTPS redirect URL.',
                'invalid_redirect_url',
                $data,
            );
        }

        return CheckoutResponse::redirect(
            redirectUrl: $redirectUrl,
            gatewayOrderId: (string) $vposOrderId,
            intRef: $paymentId,
            raw: [
                'int_ref' => $paymentId,
                'payment_id' => $paymentId,
                'opaque' => $opaque,
                'response' => $data,
            ],
        );
    }

    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
    {
        $env = $this->resolveEnvironment();
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return TransactionResult::rejected(
                'Ameriabank vPOS credentials are incomplete.',
                $payload,
                self::SLUG,
            );
        }

        $paymentId = $this->extractField($payload, ['paymentID', 'PaymentID', 'paymentid', 'id']);
        $orderId = $this->extractField($payload, ['orderID', 'OrderID', 'orderId']);
        $opaque = $this->extractField($payload, ['opaque', 'Opaque']);

        if ($paymentId === '') {
            return TransactionResult::rejected(
                'Missing Ameriabank PaymentID in return payload.',
                $payload,
                self::SLUG,
            );
        }

        if ($opaque !== '' && ! self::verifyOpaque($opaque, $creds['password'])) {
            return TransactionResult::rejected(
                'Invalid Ameriabank Opaque verification token.',
                $payload,
                self::SLUG,
            );
        }

        return $this->queryPaymentDetails($paymentId, $orderId, $env);
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Ameriabank vPOS credentials are incomplete.',
                driver: self::SLUG,
            );
        }

        $paymentId = $reference->intRef;
        if ($paymentId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Cannot capture: missing Ameriabank PaymentID (intRef).',
                driver: self::SLUG,
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                intRef: $paymentId,
                message: 'Capture amount must be greater than zero.',
                driver: self::SLUG,
            );
        }

        $resp = $this->postJson(
            $creds['base_url'] . '/api/VPOS/ConfirmPayment',
            [
                'PaymentID' => $paymentId,
                'Username' => $creds['username'],
                'Password' => $creds['password'],
                'Amount' => round($amount, 2),
            ],
        );

        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $paymentId,
                message: $resp['error'],
                raw: $resp,
                driver: self::SLUG,
            );
        }

        $data = $resp['data'];
        $rc = isset($data['ResponseCode']) ? trim((string) $data['ResponseCode']) : '';
        $msg = isset($data['ResponseMessage']) ? (string) $data['ResponseMessage'] : '';
        $approved = $rc === '00';

        return new TransactionResult(
            verified: $approved,
            status: $approved ? TransactionStatus::Completed : TransactionStatus::Failed,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $paymentId,
            responseCode: $rc,
            amount: round($amount, 2),
            currency: Currency::normalize($reference->currency),
            message: AmeriaVposErrors::formatMessage($rc, $msg),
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
                message: 'Ameriabank vPOS credentials are incomplete.',
                driver: self::SLUG,
            );
        }

        $paymentId = $reference->intRef;
        if ($paymentId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Cannot refund: missing Ameriabank PaymentID (intRef).',
                driver: self::SLUG,
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                intRef: $paymentId,
                message: 'Refund amount must be greater than zero.',
                driver: self::SLUG,
            );
        }

        $origAmount = $reference->amount ?? $amount;
        $isPreauth = $reference->status === TransactionStatus::Authorized;
        $within72h = $reference->createdAt !== null
            && (time() - $reference->createdAt->getTimestamp()) < (72 * 3600);
        $isFullCancel = $isPreauth || (abs($amount - $origAmount) < 0.01 && $within72h);

        if ($isFullCancel) {
            $cancelResp = $this->postJson(
                $creds['base_url'] . '/api/VPOS/CancelPayment',
                [
                    'PaymentID' => $paymentId,
                    'Username' => $creds['username'],
                    'Password' => $creds['password'],
                ],
            );

            // Never fall through to RefundPayment on a network/transport error:
            // CancelPayment may have succeeded remotely before the timeout.
            if (! $cancelResp['ok']) {
                return new TransactionResult(
                    verified: false,
                    status: TransactionStatus::Failed,
                    gatewayOrderId: $reference->gatewayOrderId,
                    intRef: $paymentId,
                    message: $cancelResp['error'],
                    raw: $cancelResp,
                    driver: self::SLUG,
                );
            }

            $data = $cancelResp['data'];
            $rc = isset($data['ResponseCode']) ? trim((string) $data['ResponseCode']) : '';
            $msg = isset($data['ResponseMessage']) ? (string) $data['ResponseMessage'] : '';

            if ($rc === '00') {
                return new TransactionResult(
                    verified: true,
                    status: TransactionStatus::Refunded,
                    gatewayOrderId: $reference->gatewayOrderId,
                    intRef: $paymentId,
                    responseCode: $rc,
                    amount: round($amount, 2),
                    currency: Currency::normalize($reference->currency),
                    message: AmeriaVposErrors::formatMessage($rc, $msg),
                    raw: $data,
                    driver: self::SLUG,
                );
            }

            // Pre-auth reversals cannot fall back to RefundPayment.
            if ($isPreauth) {
                return new TransactionResult(
                    verified: false,
                    status: TransactionStatus::Failed,
                    gatewayOrderId: $reference->gatewayOrderId,
                    intRef: $paymentId,
                    responseCode: $rc,
                    message: AmeriaVposErrors::formatMessage($rc, $msg),
                    raw: $data,
                    driver: self::SLUG,
                );
            }
        }

        $refundResp = $this->postJson(
            $creds['base_url'] . '/api/VPOS/RefundPayment',
            [
                'PaymentID' => $paymentId,
                'Username' => $creds['username'],
                'Password' => $creds['password'],
                'Amount' => round($amount, 2),
            ],
        );

        if (! $refundResp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $reference->gatewayOrderId,
                intRef: $paymentId,
                message: $refundResp['error'],
                raw: $refundResp,
                driver: self::SLUG,
            );
        }

        $data = $refundResp['data'];
        $rc = isset($data['ResponseCode']) ? trim((string) $data['ResponseCode']) : '';
        $msg = isset($data['ResponseMessage']) ? (string) $data['ResponseMessage'] : '';
        $approved = $rc === '00';
        $isPartial = $approved && $reference->amount !== null && ($amount + 0.01) < $reference->amount;

        return new TransactionResult(
            verified: $approved,
            status: $approved
                ? ($isPartial ? TransactionStatus::PartiallyRefunded : TransactionStatus::Refunded)
                : TransactionStatus::Failed,
            gatewayOrderId: $reference->gatewayOrderId,
            intRef: $paymentId,
            responseCode: $rc,
            amount: round($amount, 2),
            currency: Currency::normalize($reference->currency),
            message: AmeriaVposErrors::formatMessage($rc, $msg),
            raw: $data,
            driver: self::SLUG,
        );
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        $env = $this->resolveEnvironment($reference->environment);
        $paymentId = $reference->intRef;

        if ($paymentId === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                message: 'Missing Ameriabank PaymentID for status lookup.',
                driver: self::SLUG,
            );
        }

        return $this->queryPaymentDetails($paymentId, $reference->gatewayOrderId, $env);
    }

    /**
     * Parse a GetPaymentDetails JSON response into a normalized TransactionResult.
     *
     * @param array<string, mixed> $data
     */
    public static function parsePaymentDetails(
        array $data,
        string $paymentId,
        string $fallbackOrderId = '',
    ): TransactionResult {
        $rc = isset($data['ResponseCode']) ? trim((string) $data['ResponseCode']) : '';
        $orderStatus = isset($data['OrderStatus']) && is_numeric($data['OrderStatus']) ? (int) $data['OrderStatus'] : -1;
        $stateStr = isset($data['PaymentState']) ? strtolower(trim((string) $data['PaymentState'])) : '';
        $gwOrderId = ! empty($data['OrderID']) ? (string) $data['OrderID'] : $fallbackOrderId;
        $rrn = isset($data['rrn']) ? (string) $data['rrn'] : (isset($data['RRN']) ? (string) $data['RRN'] : '');
        $approval = isset($data['ApprovalCode']) ? (string) $data['ApprovalCode'] : '';
        $cardMasked = isset($data['CardNumber']) ? (string) $data['CardNumber'] : '';
        $actionCode = isset($data['ActionCode']) ? (string) $data['ActionCode'] : '';
        $desc = isset($data['TrxnDescription']) ? (string) $data['TrxnDescription'] : '';

        // Prefer ApprovedAmount (> 0) over requested Amount.
        $amountRaw = (isset($data['ApprovedAmount']) && is_numeric($data['ApprovedAmount']) && is_finite((float) $data['ApprovedAmount']) && (float) $data['ApprovedAmount'] > 0)
            ? $data['ApprovedAmount']
            : (isset($data['Amount']) && is_numeric($data['Amount']) && is_finite((float) $data['Amount']) ? $data['Amount'] : null);
        $amount = $amountRaw !== null ? round((float) $amountRaw, 2) : null;

        // Fail closed on unknown non-empty currency.
        $currencyRaw = isset($data['Currency']) ? trim((string) $data['Currency']) : '';
        $currency = $currencyRaw !== '' ? Currency::normalize($currencyRaw) : null;
        if ($currencyRaw !== '' && $currency === null) {
            return TransactionResult::rejected(
                sprintf('Unknown currency "%s" in Ameriabank GetPaymentDetails response.', $currencyRaw),
                $data,
                self::SLUG,
            );
        }

        // Fail closed on missing/empty status.
        if ($orderStatus < 0 && $stateStr === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $gwOrderId,
                intRef: $paymentId,
                responseCode: $rc,
                message: $desc !== '' ? $desc : 'Ameriabank GetPaymentDetails returned an incomplete status response.',
                raw: $data,
                driver: self::SLUG,
            );
        }

        if ($orderStatus === 2 || $stateStr === 'payment_deposited') {
            $status = ($rc === '00' || $rc === '') ? TransactionStatus::Completed : TransactionStatus::Failed;
        } elseif ($orderStatus === 1 || $stateStr === 'payment_approved') {
            $status = ($rc === '00' || $rc === '') ? TransactionStatus::Authorized : TransactionStatus::Failed;
        } elseif ($orderStatus === 4 || $stateStr === 'payment_refunded') {
            $status = TransactionStatus::Refunded;
        } elseif ($orderStatus === 3 || $stateStr === 'payment_void') {
            $status = TransactionStatus::Cancelled;
        } elseif (in_array($orderStatus, [0, 5], true) || in_array($stateStr, ['payment_started', 'payment_autoauthorized'], true)) {
            $status = TransactionStatus::Pending;
        } else {
            $status = TransactionStatus::Failed;
        }

        $message = AmeriaVposErrors::formatMessage(
            $rc,
            $desc !== '' ? $desc : AmeriaVposErrors::orderStatusLabel($orderStatus),
        );

        return new TransactionResult(
            verified: true,
            status: $status,
            gatewayOrderId: $gwOrderId,
            rrn: $rrn,
            intRef: $paymentId,
            approvalCode: $approval,
            actionCode: $actionCode,
            responseCode: $rc,
            amount: $amount,
            currency: $currency,
            cardMasked: $cardMasked,
            message: $message,
            httpReply: 'OK',
            httpStatus: 200,
            raw: $data,
            driver: self::SLUG,
        );
    }

    private function queryPaymentDetails(string $paymentId, string $orderId, string $environment): TransactionResult
    {
        $creds = $this->resolveCredentials($environment);
        if (! $this->isConfigured($environment)) {
            return TransactionResult::rejected(
                'Ameriabank vPOS credentials are incomplete.',
                [],
                self::SLUG,
            );
        }

        $resp = $this->postJson(
            $creds['base_url'] . '/api/VPOS/GetPaymentDetails',
            [
                'PaymentID' => $paymentId,
                'Username' => $creds['username'],
                'Password' => $creds['password'],
            ],
        );

        if (! $resp['ok']) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                gatewayOrderId: $orderId,
                intRef: $paymentId,
                message: $resp['error'],
                raw: $resp,
                driver: self::SLUG,
            );
        }

        $dataOpaque = $this->extractField($resp['data'], ['Opaque', 'opaque']);
        if ($dataOpaque !== '' && ! self::verifyOpaque($dataOpaque, $creds['password'])) {
            return TransactionResult::rejected(
                'Invalid Ameriabank Opaque verification token in payment details.',
                $resp['data'],
                self::SLUG,
            );
        }

        return self::parsePaymentDetails($resp['data'], $paymentId, $orderId);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{ok: bool, error: string, data: array<string, mixed>}
     */
    private function postJson(string $url, array $body): array
    {
        if (! $this->isValidHttpsBaseUrl($url)) {
            return [
                'ok' => false,
                'error' => 'Invalid Ameriabank vPOS endpoint URL: must be a valid https:// URL.',
                'data' => [],
            ];
        }

        try {
            $response = $this->newSecureHttpRequest()
                ->acceptJson()
                ->asJson()
                ->post($url, $body);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => sprintf('Could not connect to Ameriabank vPOS: %s', PayloadRedactor::redactString($e->getMessage())),
                'data' => [],
            ];
        }

        $httpCode = $response->status();
        $decoded = $response->json();

        if ($httpCode < 200 || $httpCode >= 300 || ! is_array($decoded)) {
            return [
                'ok' => false,
                'error' => sprintf('Unexpected Ameriabank vPOS response (HTTP %d).', $httpCode),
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
     * @return array{base_url: string, client_id: string, username: string, password: string, order_id_offset: int}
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
            'client_id' => trim((string) ($envConfig['client_id'] ?? '')),
            'username' => trim((string) ($envConfig['username'] ?? '')),
            'password' => trim((string) ($envConfig['password'] ?? '')),
            'order_id_offset' => max(0, (int) ($envConfig['order_id_offset'] ?? 0)),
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
