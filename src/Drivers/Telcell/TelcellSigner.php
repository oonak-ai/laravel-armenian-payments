<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Telcell;

use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;

/**
 * Telcell Wallet MD5 Security Code & Callback Checksum helper (WEB Protocol v1).
 *
 * - Request security_code = md5(shop_key . issuer . currency . price . base64(product) . base64(issuer_id) . valid_days)
 * - Callback checksum     = md5(shop_key . invoice . issuer_id . payment_id . currency . sum . time . status)
 */
final class TelcellSigner
{
    /**
     * @throws InvalidSignatureException When shopKey is empty.
     */
    public static function computeRequestCode(
        string $shopKey,
        string $issuer,
        string $currency,
        string $price,
        string $productB64,
        string $issuerIdB64,
        string $validDays,
    ): string {
        if (trim($shopKey) === '') {
            throw new InvalidSignatureException('Telcell shop_key must not be empty.');
        }

        return hash(
            'md5',
            $shopKey
            . $issuer
            . $currency
            . $price
            . $productB64
            . $issuerIdB64
            . $validDays,
        );
    }

    /**
     * @throws InvalidSignatureException When shopKey is empty.
     */
    public static function computeCallbackChecksum(
        string $shopKey,
        string $invoice,
        string $issuerId,
        string $paymentId,
        string $currency,
        string $sum,
        string $time,
        string $status,
    ): string {
        if (trim($shopKey) === '') {
            throw new InvalidSignatureException('Telcell shop_key must not be empty.');
        }

        return hash(
            'md5',
            $shopKey
            . $invoice
            . $issuerId
            . $paymentId
            . $currency
            . $sum
            . $time
            . $status,
        );
    }

    /**
     * Timing-safe verification of incoming Telcell callback checksum.
     *
     * @param array<string, mixed> $payload
     */
    public static function verifyCallbackChecksum(array $payload, string $shopKey): bool
    {
        if (trim($shopKey) === '') {
            return false;
        }

        $received = isset($payload['checksum']) && is_scalar($payload['checksum'])
            ? strtolower(trim((string) $payload['checksum']))
            : '';

        if ($received === '' || ! ctype_xdigit($received)) {
            return false;
        }

        $expected = self::computeCallbackChecksum(
            $shopKey,
            isset($payload['invoice']) && is_scalar($payload['invoice']) ? (string) $payload['invoice'] : '',
            isset($payload['issuer_id']) && is_scalar($payload['issuer_id']) ? (string) $payload['issuer_id'] : '',
            isset($payload['payment_id']) && is_scalar($payload['payment_id']) ? (string) $payload['payment_id'] : '',
            isset($payload['currency']) && is_scalar($payload['currency']) ? (string) $payload['currency'] : '',
            isset($payload['sum']) && is_scalar($payload['sum']) ? (string) $payload['sum'] : '',
            isset($payload['time']) && is_scalar($payload['time']) ? (string) $payload['time'] : '',
            isset($payload['status']) && is_scalar($payload['status']) ? (string) $payload['status'] : '',
        );

        return hash_equals(strtolower($expected), $received);
    }
}
