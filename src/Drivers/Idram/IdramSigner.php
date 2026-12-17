<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Idram;

use OonaTools\ArmenianPayments\Exceptions\InvalidSignatureException;

/**
 * Idram Merchant API MD5 Checksum Calculator & Timing-Safe Verifier.
 *
 * EDP_CHECKSUM = strtoupper(md5(EDP_REC_ACCOUNT:EDP_AMOUNT:SECRET_KEY:EDP_BILL_NO:EDP_PAYER_ACCOUNT:EDP_TRANS_ID:EDP_TRANS_DATE))
 */
final class IdramSigner
{
    /**
     * @throws InvalidSignatureException When recAccount or secretKey is empty.
     */
    public static function computeChecksum(
        string $recAccount,
        string $amount,
        string $secretKey,
        string $billNo,
        string $payerAccount,
        string $transId,
        string $transDate,
    ): string {
        if (trim($recAccount) === '' || trim($secretKey) === '') {
            throw new InvalidSignatureException('Idram recAccount and secretKey must not be empty.');
        }

        $source = implode(':', [
            $recAccount,
            $amount,
            $secretKey,
            $billNo,
            $payerAccount,
            $transId,
            $transDate,
        ]);

        return strtoupper(md5($source));
    }

    /**
     * Timing-safe verification of incoming Idram EDP_CHECKSUM.
     *
     * @param array<string, mixed> $payload
     */
    public static function verifyChecksum(array $payload, string $recAccount, string $secretKey): bool
    {
        if (trim($recAccount) === '' || trim($secretKey) === '') {
            return false;
        }

        $received = isset($payload['EDP_CHECKSUM']) && is_scalar($payload['EDP_CHECKSUM'])
            ? strtoupper(trim((string) $payload['EDP_CHECKSUM']))
            : '';

        if ($received === '' || ! ctype_xdigit($received)) {
            return false;
        }

        $expected = self::computeChecksum(
            $recAccount,
            isset($payload['EDP_AMOUNT']) && is_scalar($payload['EDP_AMOUNT']) ? (string) $payload['EDP_AMOUNT'] : '',
            $secretKey,
            isset($payload['EDP_BILL_NO']) && is_scalar($payload['EDP_BILL_NO']) ? (string) $payload['EDP_BILL_NO'] : '',
            isset($payload['EDP_PAYER_ACCOUNT']) && is_scalar($payload['EDP_PAYER_ACCOUNT']) ? (string) $payload['EDP_PAYER_ACCOUNT'] : '',
            isset($payload['EDP_TRANS_ID']) && is_scalar($payload['EDP_TRANS_ID']) ? (string) $payload['EDP_TRANS_ID'] : '',
            isset($payload['EDP_TRANS_DATE']) && is_scalar($payload['EDP_TRANS_DATE']) ? (string) $payload['EDP_TRANS_DATE'] : '',
        );

        return hash_equals($expected, $received);
    }
}
