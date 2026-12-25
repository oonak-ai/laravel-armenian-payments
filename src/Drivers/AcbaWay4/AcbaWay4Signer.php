<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\AcbaWay4;

use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;

/**
 * OpenWay WAY4 e-Commerce Gateway MAC (P_SIGN) Signer & Verifier (CGI 3.5.3).
 */
final class AcbaWay4Signer
{
    public const AUTH_REQUEST_FIELDS = [
        'AMOUNT',
        'CURRENCY',
        'ORDER',
        'DESC',
        'MERCH_NAME',
        'MERCH_URL',
        'MERCHANT',
        'TERMINAL',
        'EMAIL',
        'TRTYPE',
        'COUNTRY',
        'MERCH_GMT',
        'TIMESTAMP',
        'NONCE',
        'BACKREF',
    ];

    public const COMPLETION_REQUEST_FIELDS = [
        'ORDER',
        'AMOUNT',
        'CURRENCY',
        'RRN',
        'INT_REF',
        'TRTYPE',
        'TERMINAL',
        'TIMESTAMP',
        'NONCE',
    ];

    public const RESPONSE_FIELDS = [
        'TERMINAL',
        'TRTYPE',
        'ORDER',
        'AMOUNT',
        'CURRENCY',
        'ACTION',
        'RC',
        'APPROVAL',
        'RRN',
        'INT_REF',
        'TIMESTAMP',
        'NONCE',
    ];

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $fieldOrder
     */
    public static function buildMacSource(array $fields, array $fieldOrder): string
    {
        $source = '';

        foreach ($fieldOrder as $key) {
            if (! array_key_exists($key, $fields) || $fields[$key] === null) {
                $source .= '-';
                continue;
            }

            $val = (string) $fields[$key];
            if ($val === '') {
                $source .= '-';
                continue;
            }

            $source .= strlen($val) . $val;
        }

        return $source;
    }

    public static function resolveKeyBytes(string $secret, string $keyFormat = 'auto'): string
    {
        $secret = trim($secret);
        $format = strtolower(trim($keyFormat));

        if ($format === 'raw') {
            return $secret;
        }

        if ($format === 'hex') {
            if ($secret !== '' && strlen($secret) % 2 === 0 && ctype_xdigit($secret)) {
                $decoded = hex2bin($secret);
                if ($decoded !== false) {
                    return $decoded;
                }
            }

            return $secret;
        }

        if (strlen($secret) >= 28 && strlen($secret) % 2 === 0 && ctype_xdigit($secret)) {
            $decoded = hex2bin($secret);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $secret;
    }

    /**
     * @throws InvalidSignatureException When the secret key is empty.
     */
    public static function sign(
        string $macSource,
        string $secret,
        string $algorithm = 'sha1',
        string $keyFormat = 'auto',
    ): string {
        if (trim($secret) === '') {
            throw new InvalidSignatureException('ACBA WAY4 secret key must not be empty when signing.');
        }

        $algo = self::normalizeAlgorithm($algorithm);
        $key = self::resolveKeyBytes($secret, $keyFormat);

        return strtoupper(hash_hmac($algo, $macSource, $key));
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $fieldOrder
     *
     * @throws InvalidSignatureException When the secret key is empty.
     */
    public static function signFields(
        array $fields,
        array $fieldOrder,
        string $secret,
        string $algorithm = 'sha1',
        string $keyFormat = 'auto',
    ): string {
        $source = self::buildMacSource($fields, $fieldOrder);

        return self::sign($source, $secret, $algorithm, $keyFormat);
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $fieldOrder
     */
    public static function verifyFields(
        array $fields,
        array $fieldOrder,
        string $received,
        string $secret,
        string $algorithm = 'sha1',
        string $keyFormat = 'auto',
    ): bool {
        if (trim($secret) === '') {
            return false;
        }

        $received = strtoupper(trim($received));
        if ($received === '' || ! ctype_xdigit($received)) {
            return false;
        }

        $expected = self::signFields($fields, $fieldOrder, $secret, $algorithm, $keyFormat);

        return hash_equals($expected, $received);
    }

    public static function generateNonce(int $numBytes = 16): string
    {
        $numBytes = max(8, min(32, $numBytes));

        return strtoupper(bin2hex(random_bytes($numBytes)));
    }

    public static function utcTimestamp(?int $unixTime = null): string
    {
        return $unixTime === null ? gmdate('YmdHis') : gmdate('YmdHis', $unixTime);
    }

    /**
     * @throws InvalidSignatureException When the MAC algorithm is unsupported.
     */
    public static function normalizeAlgorithm(string $algorithm): string
    {
        $algo = strtolower(trim($algorithm));
        $algo = str_replace(['hmac_', 'hmac-', '-'], '', $algo);

        if (in_array($algo, ['sha1', 'sha256', 'sha512'], true)) {
            return $algo;
        }

        throw new InvalidSignatureException(sprintf(
            'Unsupported ACBA WAY4 MAC algorithm "%s". Expected sha1, sha256, or sha512.',
            $algorithm,
        ));
    }
}
