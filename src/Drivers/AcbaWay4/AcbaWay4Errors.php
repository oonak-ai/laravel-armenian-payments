<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\AcbaWay4;

/**
 * ACBA Bank WAY4 ACTION & ISO 8583 Response Code (RC) dictionary.
 */
final class AcbaWay4Errors
{
    public static function actionLabel(string $action): string
    {
        $map = [
            '0' => 'Transaction successfully completed',
            '1' => 'Duplicate transaction detected',
            '2' => 'Transaction declined',
            '3' => 'Transaction processing error',
        ];

        $key = trim($action);

        return $map[$key] ?? sprintf('Unknown gateway action (%s)', $key);
    }

    public static function rcLabel(string $rc): string
    {
        $map = [
            '00' => 'Approved',
            '01' => 'Refer to card issuer',
            '03' => 'Invalid merchant',
            '04' => 'Pick up card',
            '05' => 'Do not honor (declined by card issuer)',
            '12' => 'Invalid transaction',
            '13' => 'Invalid amount',
            '14' => 'Invalid card number',
            '15' => 'No such issuer',
            '30' => 'Format error',
            '33' => 'Expired card',
            '41' => 'Lost card',
            '43' => 'Stolen card',
            '51' => 'Insufficient funds',
            '54' => 'Expired card',
            '55' => 'Incorrect PIN',
            '57' => 'Transaction not permitted to cardholder',
            '58' => 'Transaction not permitted to terminal',
            '59' => 'Suspected fraud',
            '61' => 'Exceeds withdrawal amount limit',
            '62' => 'Restricted card',
            '63' => 'Security violation',
            '65' => 'Activity count limit exceeded',
            '75' => 'PIN entry tries exceeded',
            '82' => 'Incorrect CVV / CVC2',
            '85' => 'No reason to decline',
            '88' => 'Cryptographic failure',
            '89' => 'Authentication failed (3-D Secure)',
            '91' => 'Issuer or switch is inoperative',
            '94' => 'Duplicate transmission',
            '96' => 'System malfunction',
            '-1' => 'Mandatory request field is missing',
            '-2' => 'Bad CGI request',
            '-3' => 'No or invalid response received',
            '-4' => 'Server is not responding',
            '-5' => 'Connection failed',
            '-6' => 'Configuration error',
            '-7' => 'Invalid gateway response',
            '-10' => 'Error in the AMOUNT field',
            '-11' => 'Error in the CURRENCY field',
            '-12' => 'Error in the ORDER field',
            '-13' => 'Error in the DESC field',
            '-15' => 'Error in the RRN field',
            '-16' => 'Error in the INT_REF field',
            '-17' => 'Access denied (IP or terminal not allowed)',
            '-19' => 'Authentication failed (invalid P_SIGN / MAC)',
            '-20' => 'Expired transaction (TIMESTAMP > 1 hour difference)',
            '-21' => 'Duplicate transaction',
            '-22' => 'Invalid terminal',
            '-24' => 'Invalid merchant ID',
            '-25' => 'Invalid TRTYPE',
        ];

        $key = trim($rc);
        if ($key === '') {
            return '';
        }

        return $map[$key] ?? sprintf('Gateway response code %s', $key);
    }

    public static function format(string $action, string $rc = ''): string
    {
        $parts = [self::actionLabel($action)];
        $rc = trim($rc);

        if ($rc !== '') {
            $parts[] = sprintf('RC %s: %s', $rc, self::rcLabel($rc));
        }

        return implode(' — ', $parts);
    }
}
