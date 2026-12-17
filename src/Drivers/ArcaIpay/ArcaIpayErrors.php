<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\ArcaIpay;

/**
 * Armenian Card CJSC BPC IPay (Merchant Manual 1.55.1.0) error codes & order states.
 */
final class ArcaIpayErrors
{
    public static function orderStatusLabel(int|string $status): string
    {
        $map = [
            '0' => 'Order registered, not paid',
            '1' => 'Pre-authorization amount held (two-phase payment)',
            '2' => 'Amount deposited successfully',
            '3' => 'Authorization reversed',
            '4' => 'Transaction refunded',
            '5' => 'Authorization initiated via issuer ACS (3-D Secure)',
            '6' => 'Authorization declined',
        ];

        $key = (string) $status;

        return $map[$key] ?? 'Unknown order status (' . $key . ')';
    }

    public static function errorCodeMessage(int|string $code): string
    {
        $map = [
            '0' => 'No system error',
            '1' => 'Duplicate order number (order already registered)',
            '2' => 'Order declined due to payment credential error',
            '3' => 'Unknown or unsupported currency',
            '4' => 'Required parameter missing',
            '5' => 'Access denied or invalid parameter value',
            '6' => 'Unregistered orderId',
            '7' => 'System error or invalid state transition',
        ];

        $key = trim((string) $code);

        return $map[$key] ?? 'IPay error code ' . $key;
    }

    public static function actionCodeMessage(int|string $code): string
    {
        $map = [
            '0' => 'Approved',
            '100' => 'Declined by issuer bank',
            '101' => 'Expired card',
            '104' => 'Restricted card',
            '107' => 'Contact card issuer',
            '111' => 'Invalid card number',
            '116' => 'Insufficient funds',
            '119' => 'Transaction not permitted to cardholder',
            '121' => 'Exceeds withdrawal/spending limit',
            '125' => 'Card not effective or invalid',
            '200' => 'Declined — pick up card / fraud restriction',
            '907' => 'Issuer bank temporarily unavailable',
            '909' => 'Processing system malfunction',
            '913' => 'Duplicate transaction',
            '999' => '3-D Secure authentication failed or declined',
            '-100' => 'No payment attempts made before session expired',
        ];

        $key = trim((string) $code);

        return $map[$key] ?? '';
    }

    public static function formatMessage(
        string $errorCode,
        string $errorMsg = '',
        string $actionCode = '',
        string $actionDesc = '',
    ): string {
        $parts = [];
        $actionDesc = trim($actionDesc);
        $actionCode = trim($actionCode);
        $errorMsg = trim($errorMsg);
        $errorCode = trim($errorCode);

        if ($actionDesc !== '') {
            $parts[] = $actionDesc;
        } elseif ($actionCode !== '') {
            $mapped = self::actionCodeMessage($actionCode);
            if ($mapped !== '') {
                $parts[] = $mapped;
            }
        }

        if ($errorMsg !== '' && ($parts === [] || stripos($parts[0], $errorMsg) === false)) {
            $parts[] = $errorMsg;
        }

        if ($parts === [] && $errorCode !== '') {
            $parts[] = self::errorCodeMessage($errorCode);
        }

        return implode(' — ', $parts);
    }
}
