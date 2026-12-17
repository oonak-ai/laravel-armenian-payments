<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Ineco;

/**
 * Inecobank Payment Gateway (EPG / TSYS SmartVista v1.3) error codes and order statuses.
 */
final class InecoErrors
{
    public static function orderStatusLabel(int|string $status): string
    {
        $map = [
            '0' => 'Order registered, not paid',
            '1' => 'Pre-authorization amount put on hold (two-phase)',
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
            '1' => 'Duplicate order number or missing order identifier',
            '2' => 'Order declined due to payment credential error',
            '3' => 'Unknown or unsupported currency',
            '4' => 'Required parameter missing (orderNumber / userName)',
            '5' => 'Access denied or invalid request parameter / amount',
            '6' => 'Unregistered PaymentId / orderId',
            '7' => 'System error or operation not permitted in current transaction state',
            '10' => 'Required parameter not specified',
            '11' => 'Validation error',
        ];

        $key = trim((string) $code);

        return $map[$key] ?? 'Inecobank error code ' . $key;
    }

    public static function formatMessage(string $errorCode, string $errorMsg = '', string $actionDesc = ''): string
    {
        $parts = [];
        $actionDesc = trim($actionDesc);
        $errorMsg = trim($errorMsg);
        $errorCode = trim($errorCode);

        if ($actionDesc !== '') {
            $parts[] = $actionDesc;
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
