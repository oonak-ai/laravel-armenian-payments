<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Support;

/**
 * Recursively redacts gateway secrets, cryptographic tokens, headers, and card/PII fields
 * before payloads are written to logs or exception telemetry.
 */
final class PayloadRedactor
{
    public const REDACTED = '[REDACTED]';

    /**
     * Lowercase key substrings that must always be redacted.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEY_NEEDLES = [
        'secret',
        'password',
        'passwd',
        'merchantpass',
        'token',
        'p_sign',
        'psign',
        'checksum',
        'security_code',
        'signature',
        'ap_sig',
        'shop_key',
        'mac_key',
        'clientid',
        'client_id',
        'opaque',
        'm_info',
        'authorization',
        'bearer',
        'pan',
        'card',
        'cvv',
        'cvc',
        'email',
        'buyer',
        'payer_account',
        'expiration',
        'expiry',
        'username',
        'api_key',
        'apikey',
        'phone',
    ];

    /**
     * Container keys whose nested child keys should be inspected individually
     * rather than collapsing the entire nested object.
     *
     * @var list<string>
     */
    private const INSPECTABLE_CONTAINERS = [
        'cardauthinfo',
        'card_auth_info',
    ];

    /**
     * Recursively redact sensitive keys and credential-bearing string values.
     */
    public static function redact(mixed $data): mixed
    {
        if (is_array($data)) {
            $sanitized = [];
            foreach ($data as $key => $value) {
                $keyStr = (string) $key;
                $lower = strtolower(trim($keyStr));

                if (is_array($value) && in_array($lower, self::INSPECTABLE_CONTAINERS, true)) {
                    $sanitized[$key] = self::redact($value);
                } elseif (self::isSensitiveKey($keyStr)) {
                    $sanitized[$key] = self::REDACTED;
                } else {
                    $sanitized[$key] = self::redact($value);
                }
            }

            return $sanitized;
        }

        if (is_string($data)) {
            return self::redactString($data);
        }

        return $data;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower(trim($key));
        foreach (self::SENSITIVE_KEY_NEEDLES as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    public static function redactString(string $value): string
    {
        // Redact URL userinfo (https://user:pass@host -> https://[REDACTED]@host).
        $redacted = (string) preg_replace(
            '/(https?:\/\/)([^\/\s@]+)@/i',
            '$1' . self::REDACTED . '@',
            $value,
        );

        // Redact Bearer and Basic credentials anywhere within a string (headers, logs, exception messages).
        $redacted = (string) preg_replace(
            '/\b(Bearer|Basic)\s+[^\s,;"\'&]+/i',
            '$1 ' . self::REDACTED,
            $redacted,
        );

        // Redact X-Api-Token / X-Api-Key header-style values.
        $redacted = (string) preg_replace(
            '/\b(X-Api-Token|X-Api-Key)\s*[:=]\s*[^\s,;"\'&]+/i',
            '$1: ' . self::REDACTED,
            $redacted,
        );

        // Redact sensitive URL query parameters and key=value pairs.
        $redacted = (string) preg_replace(
            '/(ap_sig|p_sign|password|passwd|secret|client_secret|private_key|token|api_token|access_token|refresh_token|api_key|apikey|checksum|opaque)=[^&\s#,"\' ;]+/i',
            '$1=' . self::REDACTED,
            $redacted,
        );

        return $redacted;
    }
}
