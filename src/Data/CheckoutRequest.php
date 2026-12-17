<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Data;

final class CheckoutRequest
{
    public readonly string $orderId;
    public readonly string $gatewayOrderId;
    public readonly float $amount;
    public readonly string $currency;
    public readonly string $description;
    public readonly string $returnUrl;
    public readonly string $callbackUrl;
    public readonly string $customerEmail;
    public readonly string $language;
    public readonly string $merchantName;
    public readonly string $merchantUrl;
    public readonly ?string $environment;

    /** @var array<string, mixed> */
    public readonly array $extra;

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        string|int $orderId,
        float $amount,
        string $currency = 'AMD',
        string $description = '',
        string $returnUrl = '',
        string $callbackUrl = '',
        ?string $gatewayOrderId = null,
        string $customerEmail = '',
        string $language = 'hy',
        string $merchantName = '',
        string $merchantUrl = '',
        ?string $environment = null,
        array $extra = [],
    ) {
        if (! is_finite($amount)) {
            throw new \InvalidArgumentException('Checkout amount must be a finite number.');
        }

        $this->orderId = trim((string) $orderId);
        $this->gatewayOrderId = ($gatewayOrderId !== null && trim($gatewayOrderId) !== '')
            ? trim($gatewayOrderId)
            : $this->orderId;
        $this->amount = $amount;
        $this->currency = strtoupper(trim($currency));
        $this->description = $description;
        $this->returnUrl = trim($returnUrl);
        $this->callbackUrl = trim($callbackUrl);
        $this->customerEmail = trim($customerEmail);
        $this->language = trim($language);
        $this->merchantName = trim($merchantName);
        $this->merchantUrl = trim($merchantUrl);
        $this->environment = $environment !== null ? (strtolower(trim($environment)) === 'live' ? 'live' : 'test') : null;
        $this->extra = $extra;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            orderId: $data['order_id'] ?? $data['orderId'] ?? '',
            amount: (float) ($data['amount'] ?? 0.0),
            currency: (string) ($data['currency'] ?? 'AMD'),
            description: (string) ($data['description'] ?? ''),
            returnUrl: (string) ($data['return_url'] ?? $data['returnUrl'] ?? ''),
            callbackUrl: (string) ($data['callback_url'] ?? $data['callbackUrl'] ?? ''),
            gatewayOrderId: isset($data['gateway_order_id']) || isset($data['gatewayOrderId'])
                ? (string) ($data['gateway_order_id'] ?? $data['gatewayOrderId'])
                : null,
            customerEmail: (string) ($data['customer_email'] ?? $data['customerEmail'] ?? ''),
            language: (string) ($data['language'] ?? 'hy'),
            merchantName: (string) ($data['merchant_name'] ?? $data['merchantName'] ?? ''),
            merchantUrl: (string) ($data['merchant_url'] ?? $data['merchantUrl'] ?? ''),
            environment: isset($data['environment']) ? (string) $data['environment'] : null,
            extra: isset($data['extra']) && is_array($data['extra']) ? $data['extra'] : [],
        );
    }
}
