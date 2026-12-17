<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Support;

use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;

/**
 * HMAC-SHA256 signer and verifier for browser return URLs.
 *
 * Prevents forging or replaying a browser return URL for another order or driver.
 */
final class ReturnUrlSigner
{
    public const PARAM_ORDER = 'ap_order';
    public const PARAM_DRIVER = 'ap_driver';
    public const PARAM_EXPIRES = 'ap_exp';
    public const PARAM_SIGNATURE = 'ap_sig';

    private string $key;

    public function __construct(?string $key = null)
    {
        $resolved = $key;
        if ($resolved === null && function_exists('config')) {
            $resolved = (string) config('app.key', '');
        }

        $this->key = self::normalizeKey((string) $resolved);
    }

    /**
     * Sign a browser return URL with an HMAC-SHA256 token bound to orderId and driver.
     *
     * @throws InvalidSignatureException When the signing key is empty.
     */
    public function sign(
        string $url,
        string|int $orderId,
        string $driver,
        ?int $expiresAt = null,
    ): string {
        if ($this->key === '') {
            throw new InvalidSignatureException('Cannot sign return URL: application signing key is empty.');
        }

        $orderStr = trim((string) $orderId);
        $driverStr = strtolower(trim($driver));
        if ($orderStr === '' || $driverStr === '') {
            throw new InvalidSignatureException('Cannot sign return URL: orderId and driver are required.');
        }

        $exp = $expiresAt !== null ? (string) $expiresAt : '0';
        $sig = $this->computeSignature($orderStr, $driverStr, $exp);

        $params = [
            self::PARAM_ORDER => $orderStr,
            self::PARAM_DRIVER => $driverStr,
        ];
        if ($expiresAt !== null) {
            $params[self::PARAM_EXPIRES] = $exp;
        }
        $params[self::PARAM_SIGNATURE] = $sig;

        return self::appendQueryParams($url, $params);
    }

    /**
     * Verify query parameters from a browser return request.
     *
     * @param array<string, mixed> $query
     */
    public function verify(
        array $query,
        string|int $expectedOrderId,
        string $expectedDriver,
        ?int $now = null,
    ): bool {
        if ($this->key === '') {
            return false;
        }

        $orderStr = isset($query[self::PARAM_ORDER]) && is_scalar($query[self::PARAM_ORDER])
            ? trim((string) $query[self::PARAM_ORDER])
            : '';
        $driverStr = isset($query[self::PARAM_DRIVER]) && is_scalar($query[self::PARAM_DRIVER])
            ? strtolower(trim((string) $query[self::PARAM_DRIVER]))
            : '';
        $sig = isset($query[self::PARAM_SIGNATURE]) && is_scalar($query[self::PARAM_SIGNATURE])
            ? strtolower(trim((string) $query[self::PARAM_SIGNATURE]))
            : '';

        if ($orderStr === '' || $driverStr === '' || $sig === '' || ! ctype_xdigit($sig)) {
            return false;
        }

        $expectedOrderStr = trim((string) $expectedOrderId);
        $expectedDriverStr = strtolower(trim($expectedDriver));

        if (! hash_equals($expectedOrderStr, $orderStr) || ! hash_equals($expectedDriverStr, $driverStr)) {
            return false;
        }

        $exp = '0';
        if (isset($query[self::PARAM_EXPIRES]) && is_scalar($query[self::PARAM_EXPIRES]) && trim((string) $query[self::PARAM_EXPIRES]) !== '') {
            $rawExp = trim((string) $query[self::PARAM_EXPIRES]);
            if (! ctype_digit($rawExp)) {
                return false;
            }
            $exp = $rawExp;
            $currentTime = $now ?? time();
            if ((int) $exp > 0 && $currentTime > (int) $exp) {
                return false;
            }
        }

        $expectedSig = $this->computeSignature($orderStr, $driverStr, $exp);

        return hash_equals($expectedSig, $sig);
    }

    /**
     * Verify a full signed URL string.
     */
    public function verifyUrl(
        string $url,
        string|int $expectedOrderId,
        string $expectedDriver,
        ?int $now = null,
    ): bool {
        $queryStr = (string) parse_url($url, PHP_URL_QUERY);
        if ($queryStr === '') {
            return false;
        }

        parse_str($queryStr, $query);

        return $this->verify($query, $expectedOrderId, $expectedDriver, $now);
    }

    private function computeSignature(string $orderId, string $driver, string $exp): string
    {
        $payload = $driver . '|' . $orderId . '|' . $exp;

        return hash_hmac('sha256', $payload, $this->key);
    }

    private static function normalizeKey(string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        return $key;
    }

    /**
     * @param array<string, string> $params
     */
    private static function appendQueryParams(string $url, array $params): string
    {
        $fragment = '';
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $fragment = substr($url, $hashPos);
            $url = substr($url, 0, $hashPos);
        }

        $existingQuery = '';
        $base = $url;
        $qPos = strpos($url, '?');
        if ($qPos !== false) {
            $base = substr($url, 0, $qPos);
            $existingQuery = substr($url, $qPos + 1);
        }

        $merged = [];
        if ($existingQuery !== '') {
            parse_str($existingQuery, $merged);
        }

        foreach ($params as $k => $v) {
            $merged[$k] = $v;
        }

        return $base . '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }
}
