# Armenian Payments for Laravel (`oonatools/armenian-payments`)

Production-ready, security-hardened Laravel package providing a unified driver API for all 9 major Armenian banks and e-wallets.

## Supported Gateways (9 Drivers)

| Driver Slug | Gateway | Flow | Currencies | Pre-Auth & Capture | Refund / Reversal | Status Check |
| :--- | :--- | :--- | :--- | :---: | :---: | :---: |
| `acba` | ACBA Bank (WAY4 CGI 3.5.3) | `form_post` | AMD, USD, EUR, RUB | Yes (`TRTYPE=0` / `21`) | Yes (`TRTYPE=24`) | Callback-driven |
| `ameria` | Ameriabank (vPOS 3.1 REST) | `redirect` | AMD, USD, EUR, RUB | Yes (`ConfirmPayment`) | Yes (`CancelPayment` / `RefundPayment`) | Yes (`GetPaymentDetails`) |
| `ineco` | Inecobank (PG / SmartVista REST) | `redirect` | AMD, USD, EUR, RUB | Yes (`registerPreAuth.do` / `deposit.do`) | Yes (`reverse.do` / `refund.do`) | Yes (`getOrderStatusExtended.do`) |
| `araratbank` | AraratBank (ArCa BPC IPay) | `redirect` | AMD, USD, EUR, RUB | Yes | Yes | Yes |
| `conversebank` | Converse Bank (ArCa BPC IPay) | `redirect` | AMD, USD, EUR, RUB | Yes | Yes | Yes |
| `armeconombank` | ArmEconomBank (ArCa BPC IPay) | `redirect` | AMD, USD, EUR, RUB | Yes | Yes | Yes |
| `idram` | Idram Wallet & Rocket Line | `form_post` | AMD | No | Portal only | Callback (`RESULT_URL`) |
| `telcell` | Telcell Wallet (WEB v1) | `form_post` | AMD | No | Portal only | Callback |
| `fastshift` | FastShift Wallet (REST) | `redirect` | AMD | No | Portal only | Yes (`/vpos/order/status`) |

## Requirements

- PHP `^8.1`
- Laravel `10.x`, `11.x`, or `12.x`

## Installation

```bash
composer require oonatools/armenian-payments
```

Publish the configuration file:

```bash
php artisan vendor:publish --tag=armenian-payments-config
```

Laravel auto-discovery registers `ArmenianPaymentsServiceProvider` and the `ArmenianPayments` facade automatically.

## Environment Configuration (`.env`)

```dotenv
ARMENIAN_PAYMENTS_DRIVER=acba
ARMENIAN_PAYMENTS_ENV=test          # test or live
ARMENIAN_PAYMENTS_HTTP_TIMEOUT=30
ARMENIAN_PAYMENTS_ROUTES_ENABLED=false
ARMENIAN_PAYMENTS_ROUTES_PREFIX=armenian-payments

# ACBA Bank (WAY4)
ACBA_TEST_MERCHANT_ID=
ACBA_TEST_TERMINAL_ID=
ACBA_TEST_SECRET_KEY=
ACBA_LIVE_MERCHANT_ID=
ACBA_LIVE_TERMINAL_ID=
ACBA_LIVE_SECRET_KEY=
ACBA_MAC_ALGORITHM=sha1             # sha1, sha256, or sha512
ACBA_SECRET_KEY_FORMAT=auto         # auto, raw, or hex
ACBA_TRANSACTION_MODE=sale          # sale or preauth

# Ameriabank (vPOS 3.1)
AMERIA_TEST_CLIENT_ID=
AMERIA_TEST_USERNAME=
AMERIA_TEST_PASSWORD=
AMERIA_TEST_ORDER_ID_OFFSET=0
AMERIA_LIVE_CLIENT_ID=
AMERIA_LIVE_USERNAME=
AMERIA_LIVE_PASSWORD=

# Inecobank (PG REST)
INECO_TEST_USERNAME=
INECO_TEST_PASSWORD=
INECO_LIVE_USERNAME=
INECO_LIVE_PASSWORD=
INECO_TRANSACTION_MODE=sale         # sale or preauth
INECO_REQUEST_FORMAT=json           # json or form

# AraratBank / Converse Bank / ArmEconomBank (BPC IPay)
ARARATBANK_TEST_USERNAME=
ARARATBANK_TEST_PASSWORD=
ARARATBANK_LIVE_USERNAME=
ARARATBANK_LIVE_PASSWORD=
# Optional live per-currency credentials (also supported for CONVERSEBANK_* & ARMECONOMBANK_*):
ARARATBANK_LIVE_USD_USERNAME=
ARARATBANK_LIVE_USD_PASSWORD=
ARARATBANK_LIVE_EUR_USERNAME=
ARARATBANK_LIVE_EUR_PASSWORD=
ARARATBANK_LIVE_RUB_USERNAME=
ARARATBANK_LIVE_RUB_PASSWORD=

CONVERSEBANK_TEST_USERNAME=
CONVERSEBANK_TEST_PASSWORD=
CONVERSEBANK_LIVE_USERNAME=
CONVERSEBANK_LIVE_PASSWORD=

ARMECONOMBANK_TEST_USERNAME=
ARMECONOMBANK_TEST_PASSWORD=
ARMECONOMBANK_LIVE_USERNAME=
ARMECONOMBANK_LIVE_PASSWORD=

# Idram Wallet & Rocket Line
IDRAM_TEST_REC_ACCOUNT=
IDRAM_TEST_SECRET_KEY=
IDRAM_TEST_EMAIL=
IDRAM_LIVE_REC_ACCOUNT=
IDRAM_LIVE_SECRET_KEY=
IDRAM_LIVE_EMAIL=

# Telcell Wallet
TELCELL_TEST_ISSUER=
TELCELL_TEST_SHOP_KEY=
TELCELL_LIVE_ISSUER=
TELCELL_LIVE_SHOP_KEY=
TELCELL_VALID_DAYS=1

# FastShift Wallet
FASTSHIFT_TEST_BEARER_TOKEN=
FASTSHIFT_LIVE_BEARER_TOKEN=
```

## Quick Start

### 1. Start Checkout

```php
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;
use OonaTools\ArmenianPayments\Support\ReturnUrlSigner;

$returnUrl = app(ReturnUrlSigner::class)->sign(
    route('payments.return', ['driver' => 'ameria']),
    orderId: $order->id,
    driver: 'ameria',
    expiresAt: now()->addHours(2)->timestamp,
);

$response = ArmenianPayments::driver('ameria')->checkout(new CheckoutRequest(
    orderId: $order->id,
    amount: 15000.00,
    currency: 'AMD',
    description: "Order #{$order->id}",
    returnUrl: $returnUrl,
    customerEmail: $order->email,
    language: 'hy',
));

if (! $response->success) {
    abort(422, $response->errorMessage);
}

// Store $response->gatewayOrderId and $response->intRef on your transaction record.

if ($response->isRedirect()) {
    return redirect()->away($response->redirectUrl);
}

// For form_post drivers (ACBA WAY4, Idram, Telcell):
return response($response->toHtmlForm(autoSubmit: true));
```

### 2. Handle Callbacks & Verify Settlement

Always verify both cryptographic/server authenticity **and** exact amount + currency using `SettlementVerifier` before marking an order paid:

```php
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;
use OonaTools\ArmenianPayments\Support\SettlementVerifier;

$result = ArmenianPayments::driver('acba')->handleCallback($request->all(), 'callback');

if ($result->verified && $result->status === TransactionStatus::Completed) {
    if (SettlementVerifier::verify($result, expectedAmount: $order->total, expectedCurrency: $order->currency)) {
        $order->markAsPaid($result->primaryReference());
    }
}

return response($result->httpReply, $result->httpStatus)
    ->header('Content-Type', 'text/plain; charset=UTF-8');
```

### 3. Capture, Refund, and Status Check

```php
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;

$reference = new TransactionReference(
    gatewayOrderId: $payment->gateway_order_id,
    intRef: $payment->int_ref,
    rrn: $payment->rrn,
    amount: 15000.00,
    currency: 'AMD',
    status: TransactionStatus::Authorized,
    createdAt: $payment->created_at,
);

// Capture pre-authorization
$captured = ArmenianPayments::driver('ineco')->capture($reference, 15000.00);

// Refund (or reverse pre-auth)
$refunded = ArmenianPayments::driver('ameria')->refund($reference, 5000.00, 'Partial refund');

// Poll authoritative status
$status = ArmenianPayments::driver('araratbank')->fetchStatus($reference);
```

## Security Helpers

- **`SettlementVerifier`**: Fails closed if `$result->verified` is `false`, `$result->amount` is `null` or non-positive, the difference exceeds tolerance (default `0.01`), or the currency is unknown/mismatched.
- **`ReturnUrlSigner`**: Signs browser return URLs with HMAC-SHA256 using `config('app.key')` and verifies them via `hash_equals` with optional expiry enforcement.
- **`PayloadRedactor`**: Recursively redacts secrets, tokens, signatures, and card/PII fields (`password`, `secret`, `token`, `p_sign`, `clientid`, `opaque`, `m_info`, `authorization`, `bearer`, `pan`, `card`, `email`, etc.) before logging:
  ```php
  use OonaTools\ArmenianPayments\Support\PayloadRedactor;

  logger()->info('Gateway callback', PayloadRedactor::redact($request->all()));
  ```
- **Strict TLS Verification**: Every outbound HTTP driver enforces `verify => true` and never permits disabling TLS certificate verification.
- **Fail-Closed Currency Handling**: `Currency::toNumeric()` and `Currency::toAlpha()` return `null` on unknown currencies and never silently default to `AMD`.

## Optional Built-In Callback Routes & Events

Built-in routes are **disabled by default** (`ARMENIAN_PAYMENTS_ROUTES_ENABLED=false`) so installing the package never exposes unintended endpoints.

When enabled, two routes are registered under `config('armenian-payments.routes.prefix')`:
- `GET|POST /{prefix}/{driver}/callback` (`armenian-payments.callback`) — caps body size at 64 KB, invokes the driver, dispatches an event, and returns the exact gateway reply (e.g. `OK` for Idram).
- `GET|POST /{prefix}/{driver}/return` (`armenian-payments.return`) — verifies the `ReturnUrlSigner` HMAC signature (returning `403` if missing/tampered), invokes the driver in `'return'` context, and dispatches an event.

Dispatched events:
- `OonaTools\ArmenianPayments\Events\PaymentSucceeded`
- `OonaTools\ArmenianPayments\Events\PaymentAuthorized`
- `OonaTools\ArmenianPayments\Events\PaymentPending`
- `OonaTools\ArmenianPayments\Events\PaymentPrecheckRequested`
- `OonaTools\ArmenianPayments\Events\PaymentFailed`
- `OonaTools\ArmenianPayments\Events\PaymentRefunded`

## Testing with `ArmenianPayments::fake()`

```php
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Facades\ArmenianPayments;

$fake = ArmenianPayments::fake();
$fake->willRedirectTo('https://gateway.test/pay/42', gatewayOrderId: '42');

$response = ArmenianPayments::driver('ameria')->checkout(new CheckoutRequest(
    orderId: 42,
    amount: 10000,
    currency: 'AMD',
    returnUrl: 'https://shop.test/return',
));

$fake->assertCheckoutCount(1);
$fake->assertCheckoutCalled(fn (CheckoutRequest $req) => $req->orderId === '42');
```

## License

MIT License. Copyright (c) 2026 Oonak / Future Systems LLC.
