<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\AmeriaVpos;

/**
 * Ameriabank vPOS 3.1 response codes (Table 1) and payment states (Table 2).
 */
final class AmeriaVposErrors
{
    public static function orderStatusLabel(int|string $orderStatus): string
    {
        $map = [
            '0' => 'payment_started (registered, not paid)',
            '1' => 'payment_approved (pre-authorized / funds held)',
            '2' => 'payment_deposited (payment completed)',
            '3' => 'payment_void (authorization cancelled)',
            '4' => 'payment_refunded (amount refunded)',
            '5' => 'payment_autoauthorized (ACS 3-D Secure in progress)',
            '6' => 'payment_declined (authorization declined)',
        ];

        $key = (string) $orderStatus;

        return $map[$key] ?? 'Unknown state (' . $key . ')';
    }

    public static function responseCodeMessage(string $code): string
    {
        $map = [
            '00' => 'Transaction successfully completed',
            '01' => 'Order with the given number is already registered in the system',
            '02' => 'Order declined due to errors in payment details',
            '03' => 'Incorrect or unsupported currency',
            '04' => 'Required request parameter is missing',
            '05' => 'Incorrect request parameters',
            '06' => 'Unregistered OrderID',
            '07' => 'Bank system error',
            '20' => 'Incorrect Username or Password',
            '30' => 'Incorrect Opaque field value',
            '50' => 'Payment sum error',
            '0100' => 'Card declined by issuer bank (online transactions restricted)',
            '01001' => 'Payment form data input timeout',
            '0101' => 'Expired card',
            '0103' => 'Issuer bank unreachable — call issuer',
            '0104' => 'Card declined — account blocked',
            '0107' => 'Declined — contact card issuer',
            '0109' => 'Invalid merchant or terminal ID',
            '0110' => 'Invalid transaction amount',
            '0111' => 'Invalid card number (PAN)',
            '0116' => 'Insufficient funds on card',
            '0120' => 'Transaction not permitted by issuer bank',
            '0121' => 'Daily withdrawal/spending limit exceeded',
            '0123' => 'Transaction count limit exceeded',
            '0125' => 'Invalid card number or refund exceeds original amount',
            '0151017' => '3-D Secure communication error',
            '0151018' => 'Processing timeout (failed to send)',
            '0151019' => 'Processing timeout (no response from bank)',
            '02001' => 'Declined by fraud prevention rules',
            '02003' => 'SSL / non-3DS transaction restricted',
            '02005' => '3-D Secure verification failed',
            '0208' => 'Card reported lost',
            '0209' => 'Card limitations exceeded',
            '0341014' => 'General processing error',
            '0341041' => 'Refund failed',
            '071015' => 'Incorrect card details entered',
            '08204' => 'Duplicate order number',
            '09001' => 'Internal processing rejection',
            '0902' => 'Forbidden transaction',
            '0903' => 'Amount exceeds card limit',
            '0904' => 'Issuer format error',
            '0907' => 'Issuer bank temporarily unavailable',
            '0909' => 'General payment network failure',
            '0910' => 'Issuer bank unavailable',
            '0913' => 'Invalid transaction format',
            '0914' => 'Original transaction not found',
            '0999' => 'Declined by fraud or 3-D Secure check',
            '500' => 'Unknown gateway error',
            '510' => 'Incorrect parameters',
            '513' => 'Merchant does not have Refund operation permission',
            '514' => 'Merchant does not have Reverse/Cancel operation permission',
            '520' => 'Cancel window expired (72-hour limit exceeded)',
            '550' => 'Gateway system error',
            '560' => 'Operation failed',
        ];

        $key = trim($code);

        return $map[$key] ?? 'Gateway response code ' . $key;
    }

    public static function formatMessage(string $code, string $fallback = ''): string
    {
        $code = trim($code);
        $fallback = trim($fallback);
        $desc = self::responseCodeMessage($code);

        if ($fallback !== '' && stripos($desc, $fallback) === false) {
            return $code !== ''
                ? sprintf('RC %s: %s (%s)', $code, $fallback, $desc)
                : $fallback;
        }

        return $code !== '' ? sprintf('RC %s: %s', $code, $desc) : $fallback;
    }
}
