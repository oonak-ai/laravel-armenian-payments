<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\AcbaWay4;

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
 * ACBA Bank WAY4 e-Commerce Gateway (Merchant CGI 3.5.3) Driver.
 */
final class AcbaWay4Driver implements DriverInterface
{
    use MakesHttpRequests;

    public const SLUG = 'acba';

    public const DEFAULT_TEST_URL = 'https://mpi-test.acba.am:8443/cgi-bin/cgi_link';
    public const DEFAULT_LIVE_URL = 'https://mpi.acba.am/cgi-bin/cgi_link';

    public const TRTYPE_PREAUTH = '0';
    public const TRTYPE_SALE = '1';
    public const TRTYPE_COMPLETION = '21';
    public const TRTYPE_REVERSAL = '24';

    private const SUPPORTED_CURRENCIES = ['AMD', 'USD', 'EUR', 'RUB'];

    private const ALLOWED_M_INFO_KEYS = [
        'browserLanguage',
        'browserColorDepth',
        'browserScreenHeight',
        'browserScreenWidth',
        'browserTZ',
        'browserUserAgent',
        'browserIP',
        'browserAcceptHeader',
        'browserJavaEnabled',
        'browserJavascriptEnabled',
        'billAddrCity',
        'billAddrCountry',
        'billAddrLine1',
        'billAddrLine2',
        'billAddrPostCode',
        'billAddrState',
        'shipAddrCity',
        'shipAddrCountry',
        'shipAddrLine1',
        'shipAddrLine2',
        'shipAddrPostCode',
        'shipAddrState',
    ];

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
        return 'ACBA Bank (WAY4)';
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
        return false;
    }

    public function isConfigured(?string $environment = null): bool
    {
        $creds = $this->resolveCredentials($this->resolveEnvironment($environment));

        return $creds['gateway_url'] !== ''
            && $this->isValidHttpsBaseUrl($creds['gateway_url'])
            && $creds['merchant_id'] !== ''
            && $creds['terminal_id'] !== ''
            && $creds['secret_key'] !== '';
    }

    public function checkout(CheckoutRequest $request): CheckoutResponse
    {
        $env = $this->resolveEnvironment($request->environment);
        $creds = $this->resolveCredentials($env);

        if ($creds['gateway_url'] === '' || ! $this->isValidHttpsBaseUrl($creds['gateway_url'])) {
            return CheckoutResponse::failure(
                'ACBA Bank WAY4 gateway_url must be a valid https:// URL without userinfo, query, fragment, backslash, or control characters.',
                'INVALID_GATEWAY_URL',
            );
        }

        if ($creds['merchant_id'] === '' || $creds['terminal_id'] === '' || $creds['secret_key'] === '') {
            return CheckoutResponse::failure(
                'ACBA Bank WAY4 credentials are incomplete for the selected environment.',
                'NOT_CONFIGURED',
            );
        }

        if (strlen($creds['merchant_id']) > 15 || strlen($creds['terminal_id']) > 8) {
            return CheckoutResponse::failure(
                'ACBA Bank WAY4 MERCHANT ID must be <= 15 chars and TERMINAL ID <= 8 chars.',
                'INVALID_CONFIGURATION',
            );
        }

        if (! Currency::isSupported($request->currency, self::SUPPORTED_CURRENCIES)) {
            return CheckoutResponse::failure(
                sprintf('Currency %s is not supported by ACBA Bank WAY4.', $request->currency),
                'UNSUPPORTED_CURRENCY',
            );
        }

        if (! is_finite($request->amount) || $request->amount <= 0) {
            return CheckoutResponse::failure(
                'Payment amount must be greater than zero.',
                'INVALID_AMOUNT',
            );
        }

        $rawOrder = trim($request->gatewayOrderId);
        if ($rawOrder === '' || preg_match('/^\d+\z/', $rawOrder) !== 1) {
            return CheckoutResponse::failure(
                'ACBA WAY4 ORDER must contain digits only.',
                'INVALID_ORDER_ID',
            );
        }
        if (strlen($rawOrder) > 32) {
            return CheckoutResponse::failure(
                'ACBA WAY4 ORDER must not exceed 32 digits.',
                'INVALID_ORDER_ID',
            );
        }
        $orderNum = strlen($rawOrder) < 6
            ? str_pad($rawOrder, 6, '0', STR_PAD_LEFT)
            : $rawOrder;

        $trtype = (($this->config['transaction_mode'] ?? 'sale') === 'preauth')
            ? self::TRTYPE_PREAUTH
            : self::TRTYPE_SALE;

        $amountStr = Currency::formatDecimal($request->amount, 2);
        if (strlen($amountStr) > 12) {
            return CheckoutResponse::failure(
                'Payment amount exceeds ACBA WAY4 12-character AMOUNT limit.',
                'INVALID_AMOUNT',
            );
        }

        $merchName = trim((string) ($this->config['merchant_name'] ?? '')) !== ''
            ? (string) $this->config['merchant_name']
            : $request->merchantName;
        $merchUrl = trim((string) ($this->config['merchant_url'] ?? '')) !== ''
            ? (string) $this->config['merchant_url']
            : $request->merchantUrl;
        $email = trim((string) ($this->config['notification_email'] ?? ''));
        $country = strtoupper(trim((string) ($this->config['country_code'] ?? 'AM')));
        $merchGmt = trim((string) ($this->config['merch_gmt'] ?? '+4'));
        $currencyAlpha = Currency::normalize($request->currency) ?? '';

        $signedFields = [
            'AMOUNT' => $amountStr,
            'CURRENCY' => substr($currencyAlpha, 0, 3),
            'ORDER' => $orderNum,
            'DESC' => $this->truncateAsciiSafe($request->description, 50),
            'MERCH_NAME' => $this->truncateAsciiSafe($merchName, 50),
            'MERCH_URL' => substr(trim($merchUrl), 0, 250),
            'MERCHANT' => $creds['merchant_id'],
            'TERMINAL' => $creds['terminal_id'],
            'EMAIL' => substr($email, 0, 80),
            'TRTYPE' => $trtype,
            'COUNTRY' => substr($country, 0, 2),
            'MERCH_GMT' => substr($merchGmt, 0, 5),
            'TIMESTAMP' => AcbaWay4Signer::utcTimestamp(),
            'NONCE' => AcbaWay4Signer::generateNonce(16),
            'BACKREF' => substr(trim($request->returnUrl), 0, 250),
        ];

        $pSign = AcbaWay4Signer::signFields(
            $signedFields,
            AcbaWay4Signer::AUTH_REQUEST_FIELDS,
            $creds['secret_key'],
            $creds['mac_algorithm'],
            $creds['secret_key_format'],
        );

        $formFields = [];
        foreach ($signedFields as $key => $value) {
            if ((string) $value !== '') {
                $formFields[$key] = (string) $value;
            }
        }
        $formFields['P_SIGN'] = $pSign;

        if ((bool) ($this->config['send_m_info'] ?? true)) {
            $mInfo = $this->buildMInfo($request);
            if ($mInfo !== '') {
                $formFields['M_INFO'] = $mInfo;
            }
        }

        if ($request->language !== '') {
            $formFields['LANG'] = $this->mapLanguage($request->language);
        }

        return CheckoutResponse::formPost(
            formAction: $creds['gateway_url'],
            formFields: $formFields,
            gatewayOrderId: $orderNum,
            trtype: $trtype,
            raw: $formFields,
        );
    }

    public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
    {
        $data = [];
        foreach ($payload as $key => $value) {
            if (is_scalar($value)) {
                $data[strtoupper(trim((string) $key))] = trim((string) $value);
            }
        }

        $env = $this->resolveEnvironment();
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return TransactionResult::rejected(
                'ACBA Bank WAY4 credentials are not configured.',
                $data,
                self::SLUG,
            );
        }

        if (($data['ORDER'] ?? '') === '' || ! array_key_exists('ACTION', $data)) {
            return TransactionResult::rejected(
                'Missing required WAY4 callback parameters (ORDER / ACTION).',
                $data,
                self::SLUG,
            );
        }

        if (($data['TERMINAL'] ?? '') === '' || ! hash_equals($creds['terminal_id'], $data['TERMINAL'])) {
            return TransactionResult::rejected(
                'Terminal ID mismatch in ACBA WAY4 response.',
                $data,
                self::SLUG,
            );
        }

        $receivedSign = $data['P_SIGN'] ?? '';
        if ($receivedSign === '' || ! AcbaWay4Signer::verifyFields(
            $data,
            AcbaWay4Signer::RESPONSE_FIELDS,
            $receivedSign,
            $creds['secret_key'],
            $creds['mac_algorithm'],
            $creds['secret_key_format'],
        )) {
            return TransactionResult::rejected(
                'Invalid ACBA WAY4 cryptographic signature (P_SIGN).',
                $data,
                self::SLUG,
            );
        }

        return $this->mapGatewayResponse($data, true);
    }

    public function capture(TransactionReference $reference, float $amount): TransactionResult
    {
        return $this->sendBackofficeRequest(self::TRTYPE_COMPLETION, $reference, $amount);
    }

    public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult
    {
        return $this->sendBackofficeRequest(self::TRTYPE_REVERSAL, $reference, $amount);
    }

    public function fetchStatus(TransactionReference $reference): TransactionResult
    {
        return TransactionResult::unsupported(
            'ACBA WAY4 CGI 3.5.3 delivers transaction results via signed BACKREF/HTTP callback rather than a polling status endpoint.',
            self::SLUG,
        );
    }

    private function sendBackofficeRequest(
        string $trtype,
        TransactionReference $reference,
        float $amount,
    ): TransactionResult {
        $env = $this->resolveEnvironment($reference->environment);
        $creds = $this->resolveCredentials($env);

        if (! $this->isConfigured($env)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                trtype: $trtype,
                message: 'ACBA Bank WAY4 credentials are not configured.',
                driver: self::SLUG,
            );
        }

        if (! is_finite($amount) || $amount <= 0) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                trtype: $trtype,
                message: 'Transaction amount must be greater than zero.',
                driver: self::SLUG,
            );
        }

        $currency = Currency::normalize($reference->currency);
        if ($currency === null || ! in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                trtype: $trtype,
                message: sprintf('Unsupported currency "%s" for ACBA WAY4 backoffice operation.', $reference->currency),
                driver: self::SLUG,
            );
        }

        $order = trim($reference->gatewayOrderId);
        $rrn = $reference->rrn;
        $intRef = $reference->intRef;

        if ($order === '' || $rrn === '' || $intRef === '') {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                trtype: $trtype,
                message: 'Cannot complete/reverse transaction: missing ORDER, RRN, or INT_REF from original authorization.',
                driver: self::SLUG,
            );
        }

        if (preg_match('/^\d{1,32}\z/', $order) !== 1) {
            return TransactionResult::rejected(
                'ACBA WAY4 ORDER must contain 1 to 32 digits.',
                ['ORDER' => $order],
                self::SLUG,
            );
        }

        if (strlen($creds['terminal_id']) > 8) {
            return TransactionResult::rejected(
                'ACBA Bank WAY4 TERMINAL ID must not exceed 8 characters.',
                [],
                self::SLUG,
            );
        }

        $amountStr = Currency::formatDecimal($amount, 2);
        if (strlen($amountStr) > 12) {
            return TransactionResult::rejected(
                'Payment amount exceeds ACBA WAY4 12-character AMOUNT limit.',
                ['AMOUNT' => $amountStr],
                self::SLUG,
            );
        }

        $fields = [
            'ORDER' => $order,
            'AMOUNT' => $amountStr,
            'CURRENCY' => substr($currency, 0, 3),
            'RRN' => $rrn,
            'INT_REF' => $intRef,
            'TRTYPE' => $trtype,
            'TERMINAL' => $creds['terminal_id'],
            'TIMESTAMP' => AcbaWay4Signer::utcTimestamp(),
            'NONCE' => AcbaWay4Signer::generateNonce(16),
        ];

        $fields['P_SIGN'] = AcbaWay4Signer::signFields(
            $fields,
            AcbaWay4Signer::COMPLETION_REQUEST_FIELDS,
            $creds['secret_key'],
            $creds['mac_algorithm'],
            $creds['secret_key_format'],
        );

        try {
            $response = $this->newSecureHttpRequest()
                ->asForm()
                ->post($creds['gateway_url'], $fields);
        } catch (Throwable $e) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                trtype: $trtype,
                message: sprintf('Could not reach ACBA WAY4 gateway: %s', PayloadRedactor::redactString($e->getMessage())),
                driver: self::SLUG,
            );
        }

        $httpCode = $response->status();
        $body = $response->body();
        $parsed = $this->parseBackofficeResponseBody($body);

        if ($parsed === [] || ! array_key_exists('ACTION', $parsed)) {
            return new TransactionResult(
                verified: false,
                status: TransactionStatus::Failed,
                trtype: $trtype,
                message: sprintf('Unexpected response from ACBA WAY4 gateway (HTTP %d).', $httpCode),
                raw: [
                    'http_code' => $httpCode,
                    'body' => substr($body, 0, 1000),
                ],
                driver: self::SLUG,
            );
        }

        if (($parsed['TERMINAL'] ?? '') === '' || ! hash_equals($creds['terminal_id'], $parsed['TERMINAL'])) {
            return TransactionResult::rejected(
                'Terminal ID mismatch in ACBA WAY4 backoffice response.',
                $parsed,
                self::SLUG,
            );
        }

        if (($parsed['ORDER'] ?? '') === '' || ! hash_equals($order, $parsed['ORDER'])) {
            return TransactionResult::rejected(
                'ORDER mismatch in ACBA WAY4 backoffice response.',
                $parsed,
                self::SLUG,
            );
        }

        if (($parsed['TRTYPE'] ?? '') === '' || ! hash_equals($trtype, $parsed['TRTYPE'])) {
            return TransactionResult::rejected(
                'TRTYPE mismatch in ACBA WAY4 backoffice response.',
                $parsed,
                self::SLUG,
            );
        }

        if (($parsed['NONCE'] ?? '') === '' || ! hash_equals(strtoupper($fields['NONCE']), strtoupper($parsed['NONCE']))) {
            return TransactionResult::rejected(
                'Missing or mismatched NONCE in ACBA WAY4 backoffice response.',
                $parsed,
                self::SLUG,
            );
        }

        if (($parsed['P_SIGN'] ?? '') === '') {
            return TransactionResult::rejected(
                'Missing P_SIGN signature in ACBA WAY4 backoffice response.',
                $parsed,
                self::SLUG,
            );
        }

        $verified = AcbaWay4Signer::verifyFields(
            $parsed,
            AcbaWay4Signer::RESPONSE_FIELDS,
            $parsed['P_SIGN'],
            $creds['secret_key'],
            $creds['mac_algorithm'],
            $creds['secret_key_format'],
        );

        if (! $verified) {
            return TransactionResult::rejected(
                'Invalid P_SIGN signature in ACBA WAY4 backoffice response.',
                $parsed,
                self::SLUG,
            );
        }

        return $this->mapGatewayResponse($parsed, true);
    }

    /**
     * @return array<string, string>
     */
    public function parseBackofficeResponseBody(string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return [];
        }

        $result = [];
        if (stripos($trimmed, '<input') !== false && preg_match_all('/<input\b[^>]*>/i', $trimmed, $matches)) {
            foreach ($matches[0] as $tag) {
                $name = preg_match('/\bname=["\']([^"\']+)["\']/i', $tag, $nm)
                    ? strtoupper(trim(html_entity_decode($nm[1], ENT_QUOTES, 'UTF-8')))
                    : '';
                $value = preg_match('/\bvalue=["\']([^"\']*)["\']/i', $tag, $vm)
                    ? trim(html_entity_decode($vm[1], ENT_QUOTES, 'UTF-8'))
                    : '';
                if ($name !== '') {
                    $result[$name] = $value;
                }
            }
            if ($result !== []) {
                return $result;
            }
        }

        parse_str((string) preg_replace('/\r\n|\r|\n/', '&', $trimmed), $parsed);
        foreach ($parsed as $k => $v) {
            if (is_scalar($v)) {
                $result[strtoupper(trim((string) $k))] = trim((string) $v);
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $data
     */
    private function mapGatewayResponse(array $data, bool $verified): TransactionResult
    {
        $action = trim($data['ACTION'] ?? '');
        $rc = trim($data['RC'] ?? '');
        $trtype = trim($data['TRTYPE'] ?? '');

        $rawCurrency = trim($data['CURRENCY'] ?? '');
        $currency = $rawCurrency !== '' ? Currency::normalize($rawCurrency) : null;
        if ($rawCurrency !== '' && $currency === null) {
            return TransactionResult::rejected(
                sprintf('Unknown currency "%s" in ACBA WAY4 response.', $rawCurrency),
                $data,
                self::SLUG,
            );
        }

        if (! in_array($trtype, [
            self::TRTYPE_PREAUTH,
            self::TRTYPE_SALE,
            self::TRTYPE_COMPLETION,
            self::TRTYPE_REVERSAL,
        ], true)) {
            return TransactionResult::rejected(
                sprintf('Unexpected or missing TRTYPE "%s" in ACBA WAY4 response.', $trtype),
                $data,
                self::SLUG,
            );
        }

        if ($action === '0' && ($rc === '' || $rc === '00')) {
            if ($trtype === self::TRTYPE_PREAUTH) {
                $status = TransactionStatus::Authorized;
            } elseif ($trtype === self::TRTYPE_REVERSAL) {
                $status = TransactionStatus::Refunded;
            } elseif ($trtype === self::TRTYPE_SALE || $trtype === self::TRTYPE_COMPLETION) {
                $status = TransactionStatus::Completed;
            } else {
                return TransactionResult::rejected(
                    sprintf('Unexpected TRTYPE "%s" in ACBA WAY4 response.', $trtype),
                    $data,
                    self::SLUG,
                );
            }
        } else {
            $status = TransactionStatus::Failed;
        }

        $cardMasked = '';
        foreach (['MASKED_CARD', 'CARD', 'PAN'] as $cardKey) {
            if (($data[$cardKey] ?? '') !== '') {
                $cardMasked = $data[$cardKey];
                break;
            }
        }

        $rawAmount = $data['AMOUNT'] ?? '';
        $amount = ($rawAmount !== '' && is_numeric($rawAmount) && is_finite((float) $rawAmount)) ? (float) $rawAmount : null;

        return new TransactionResult(
            verified: $verified,
            status: $status,
            gatewayOrderId: $data['ORDER'] ?? '',
            rrn: $data['RRN'] ?? '',
            intRef: $data['INT_REF'] ?? '',
            approvalCode: $data['APPROVAL'] ?? '',
            trtype: $trtype,
            actionCode: $action,
            responseCode: $rc,
            amount: $amount,
            currency: $currency,
            cardMasked: $cardMasked,
            message: AcbaWay4Errors::format($action, $rc),
            httpReply: 'OK',
            httpStatus: 200,
            raw: $data,
            driver: self::SLUG,
        );
    }

    public function buildMInfo(CheckoutRequest $request): string
    {
        $info = [];
        foreach (self::ALLOWED_M_INFO_KEYS as $key) {
            if (isset($request->extra[$key]) && $request->extra[$key] !== '') {
                $val = $request->extra[$key];
                $info[$key] = is_bool($val) ? $val : (string) $val;
            }
        }

        if ($info === []) {
            return '';
        }

        $json = json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($json) || $json === '') {
            return '';
        }

        $encoded = base64_encode($json);

        return strlen($encoded) <= 35000 ? $encoded : '';
    }

    /**
     * @return array{gateway_url: string, merchant_id: string, terminal_id: string, secret_key: string, mac_algorithm: string, secret_key_format: string}
     */
    private function resolveCredentials(string $environment): array
    {
        $envConfig = isset($this->config[$environment]) && is_array($this->config[$environment])
            ? $this->config[$environment]
            : [];

        $defaultUrl = $environment === 'live' ? self::DEFAULT_LIVE_URL : self::DEFAULT_TEST_URL;
        $rawGatewayUrl = array_key_exists('gateway_url', $envConfig) ? (string) $envConfig['gateway_url'] : $defaultUrl;
        $gatewayUrl = trim($rawGatewayUrl, ' ');
        if ($gatewayUrl === '') {
            $gatewayUrl = $defaultUrl;
        }

        return [
            'gateway_url' => $gatewayUrl,
            'merchant_id' => trim((string) ($envConfig['merchant_id'] ?? '')),
            'terminal_id' => trim((string) ($envConfig['terminal_id'] ?? '')),
            'secret_key' => trim((string) ($envConfig['secret_key'] ?? '')),
            'mac_algorithm' => (string) ($this->config['mac_algorithm'] ?? 'sha1'),
            'secret_key_format' => (string) ($this->config['secret_key_format'] ?? 'auto'),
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

    private function truncateAsciiSafe(string $text, int $maxBytes): string
    {
        $clean = $this->sanitizeText($text);
        if (strlen($clean) <= $maxBytes) {
            return $clean;
        }

        return trim(mb_strcut($clean, 0, $maxBytes, 'UTF-8'));
    }
}
