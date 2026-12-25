<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Feature;

use Illuminate\Support\Facades\Event;
use OonaTools\ArmenianPayments\Contracts\DriverInterface;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Drivers\FakeDriver;
use OonaTools\ArmenianPayments\Drivers\Idram\IdramSigner;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Events\PaymentAuthorized;
use OonaTools\ArmenianPayments\Events\PaymentFailed;
use OonaTools\ArmenianPayments\Events\PaymentPending;
use OonaTools\ArmenianPayments\Events\PaymentPrecheckRequested;
use OonaTools\ArmenianPayments\Events\PaymentRefunded;
use OonaTools\ArmenianPayments\Events\PaymentSucceeded;
use OonaTools\ArmenianPayments\PaymentManager;
use OonaTools\ArmenianPayments\Support\ReturnUrlSigner;
use OonaTools\ArmenianPayments\Tests\TestCase;
use RuntimeException;

final class CallbackControllerTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('armenian-payments.routes.enabled', true);
        $app['config']->set('armenian-payments.drivers.idram.test.rec_account', '100000114');
        $app['config']->set('armenian-payments.drivers.idram.test.secret_key', 'secret-idram-key');
    }

    public function test_idram_precheck_and_confirmation_dispatch_events_and_return_exact_ok(): void
    {
        Event::fake();

        // Step (a): EDP_PRECHECK
        $this->post('/armenian-payments/idram/callback', [
            'EDP_PRECHECK' => 'YES',
            'EDP_BILL_NO' => 'ORD-501',
            'EDP_REC_ACCOUNT' => '100000114',
            'EDP_AMOUNT' => '5000.00',
        ])->assertOk()->assertContent('OK');

        Event::assertDispatched(PaymentPrecheckRequested::class, function (PaymentPrecheckRequested $e): bool {
            return $e->driver === 'idram' && $e->result->gatewayOrderId === 'ORD-501';
        });

        // Step (b): Signed confirmation
        $checksum = IdramSigner::computeChecksum(
            '100000114',
            '5000.00',
            'secret-idram-key',
            'ORD-501',
            '200000888',
            '20261217999999',
            '17/12/2026',
        );

        $this->post('/armenian-payments/idram/callback', [
            'EDP_BILL_NO' => 'ORD-501',
            'EDP_REC_ACCOUNT' => '100000114',
            'EDP_PAYER_ACCOUNT' => '200000888',
            'EDP_AMOUNT' => '5000.00',
            'EDP_TRANS_ID' => '20261217999999',
            'EDP_TRANS_DATE' => '17/12/2026',
            'EDP_CHECKSUM' => $checksum,
        ])->assertOk()->assertContent('OK');

        Event::assertDispatched(PaymentSucceeded::class, function (PaymentSucceeded $e): bool {
            return $e->driver === 'idram' && $e->result->verified && $e->result->amount === 5000.00;
        });

        // Invalid checksum -> 400 INVALID + PaymentFailed
        $this->post('/armenian-payments/idram/callback', [
            'EDP_BILL_NO' => 'ORD-501',
            'EDP_REC_ACCOUNT' => '100000114',
            'EDP_PAYER_ACCOUNT' => '200000888',
            'EDP_AMOUNT' => '5000.00',
            'EDP_TRANS_ID' => '20261217999999',
            'EDP_TRANS_DATE' => '17/12/2026',
            'EDP_CHECKSUM' => str_repeat('0', 32),
        ])->assertStatus(400)->assertContent('INVALID');

        Event::assertDispatched(PaymentFailed::class);
    }

    public function test_return_endpoint_verifies_hmac_signature_and_rejects_oversized_payload(): void
    {
        Event::fake();

        // Unsigned return request MUST be rejected with 403.
        $this->get('/armenian-payments/idram/return?EDP_BILL_NO=ORD-501')
            ->assertForbidden();

        // Tampered return signature MUST be rejected with 403.
        $signer = $this->app->make(ReturnUrlSigner::class);
        $signedUrl = $signer->sign('/armenian-payments/idram/return?EDP_BILL_NO=ORD-501', 'ORD-501', 'idram');
        $this->get($signedUrl . '00')->assertForbidden();

        // Valid signed return URL passes and dispatches PaymentPending (Idram browser return never settles).
        $this->get($signedUrl)->assertOk();
        Event::assertDispatched(PaymentPending::class, fn (PaymentPending $e): bool => $e->driver === 'idram');

        // Oversized body (> 64 KB) rejected with 413 Payload Too Large.
        $hugeJson = json_encode(['data' => str_repeat('A', 70000)]);
        $this->call(
            'POST',
            '/armenian-payments/idram/callback',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) $hugeJson,
        )->assertStatus(413);

        // Unknown driver returns 404.
        $this->post('/armenian-payments/unknown/callback')->assertNotFound();
    }

    public function test_return_preserves_signed_query_params_against_post_and_json_overwrite(): void
    {
        Event::fake();

        $manager = $this->app->make(PaymentManager::class);
        $fake = $manager->fake(new FakeDriver('idram'));

        $signer = $this->app->make(ReturnUrlSigner::class);
        $expiresAt = time() + 300;
        $signedUrl = $signer->sign('/armenian-payments/idram/return', 'ORD-SIGNED', 'idram', $expiresAt);

        parse_str((string) parse_url($signedUrl, PHP_URL_QUERY), $signedQuery);

        // Attacker attempts to overwrite signed ap_* query parameters via POST form body.
        $this->post($signedUrl, [
            ReturnUrlSigner::PARAM_ORDER => 'ORD-HIJACKED',
            ReturnUrlSigner::PARAM_DRIVER => 'acba',
            ReturnUrlSigner::PARAM_EXPIRES => '9999999999',
            ReturnUrlSigner::PARAM_SIGNATURE => '00000000',
            'extra_field' => 'ok',
        ])->assertOk();

        $this->assertCount(1, $fake->callbacks);
        $receivedFormPayload = $fake->callbacks[0]['payload'];
        $this->assertSame('ORD-SIGNED', $receivedFormPayload[ReturnUrlSigner::PARAM_ORDER]);
        $this->assertSame('idram', $receivedFormPayload[ReturnUrlSigner::PARAM_DRIVER]);
        $this->assertSame((string) $expiresAt, $receivedFormPayload[ReturnUrlSigner::PARAM_EXPIRES]);
        $this->assertSame($signedQuery[ReturnUrlSigner::PARAM_SIGNATURE], $receivedFormPayload[ReturnUrlSigner::PARAM_SIGNATURE]);

        // Attacker attempts to overwrite signed ap_* query parameters via JSON body.
        $this->postJson($signedUrl, [
            ReturnUrlSigner::PARAM_ORDER => 'ORD-JSON-HIJACKED',
            ReturnUrlSigner::PARAM_DRIVER => 'ameria',
            ReturnUrlSigner::PARAM_EXPIRES => '1',
            ReturnUrlSigner::PARAM_SIGNATURE => 'ffffffff',
        ])->assertOk();

        $this->assertCount(2, $fake->callbacks);
        $receivedJsonPayload = $fake->callbacks[1]['payload'];
        $this->assertSame('ORD-SIGNED', $receivedJsonPayload[ReturnUrlSigner::PARAM_ORDER]);
        $this->assertSame('idram', $receivedJsonPayload[ReturnUrlSigner::PARAM_DRIVER]);
        $this->assertSame((string) $expiresAt, $receivedJsonPayload[ReturnUrlSigner::PARAM_EXPIRES]);
        $this->assertSame($signedQuery[ReturnUrlSigner::PARAM_SIGNATURE], $receivedJsonPayload[ReturnUrlSigner::PARAM_SIGNATURE]);

        $manager->clearFake();
    }

    public function test_unverified_settlement_or_refund_results_never_dispatch_success_or_refund_events(): void
    {
        Event::fake();

        $manager = $this->app->make(PaymentManager::class);
        $fake = $manager->fake(new FakeDriver('idram'));

        $gatedStatuses = [
            TransactionStatus::Completed,
            TransactionStatus::Authorized,
            TransactionStatus::Refunded,
            TransactionStatus::PartiallyRefunded,
        ];

        foreach ($gatedStatuses as $status) {
            $fake->willReturnCallbackResult(new TransactionResult(
                verified: false,
                status: $status,
                gatewayOrderId: 'ORD-UNVERIFIED-' . $status->value,
                amount: 1000.00,
                currency: 'AMD',
                driver: 'idram',
            ));

            $this->post('/armenian-payments/idram/callback', ['dummy' => $status->value])->assertOk();
        }

        Event::assertDispatchedTimes(PaymentFailed::class, count($gatedStatuses));
        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertNotDispatched(PaymentAuthorized::class);
        Event::assertNotDispatched(PaymentRefunded::class);

        $manager->clearFake();
    }

    public function test_driver_exception_returns_generic_500_error_without_leaking_details(): void
    {
        Event::fake();

        $manager = $this->app->make(PaymentManager::class);
        $manager->extend('exploding', static fn (): DriverInterface => new class () implements DriverInterface {
            public function slug(): string { return 'exploding'; }
            public function name(): string { return 'Exploding Driver'; }
            public function supportedCurrencies(): array { return ['AMD']; }
            public function supportsPreAuth(): bool { return false; }
            public function supportsRefund(): bool { return false; }
            public function supportsStatusCheck(): bool { return false; }
            public function isConfigured(?string $environment = null): bool { return true; }
            public function checkout(CheckoutRequest $request): CheckoutResponse { return CheckoutResponse::failure('no'); }
            public function handleCallback(array $payload, string $context = 'callback'): TransactionResult
            {
                throw new RuntimeException('TOP_SECRET_CREDENTIAL_LEAK_12345');
            }
            public function capture(TransactionReference $reference, float $amount): TransactionResult { return TransactionResult::unsupported(); }
            public function refund(TransactionReference $reference, float $amount, string $reason = ''): TransactionResult { return TransactionResult::unsupported(); }
            public function fetchStatus(TransactionReference $reference): TransactionResult { return TransactionResult::unsupported(); }
        });

        $callbackResponse = $this->post('/armenian-payments/exploding/callback', ['foo' => 'bar']);
        $callbackResponse->assertStatus(500)->assertContent('ERROR');
        $this->assertStringNotContainsString('TOP_SECRET_CREDENTIAL_LEAK_12345', $callbackResponse->getContent());

        $signer = $this->app->make(ReturnUrlSigner::class);
        $signedUrl = $signer->sign('/armenian-payments/exploding/return', 'ORD-99', 'exploding');
        $returnResponse = $this->get($signedUrl);
        $returnResponse->assertStatus(500)->assertContent('ERROR');
        $this->assertStringNotContainsString('TOP_SECRET_CREDENTIAL_LEAK_12345', $returnResponse->getContent());
    }

    public function test_route_driver_constraint_rejects_invalid_driver_slug_characters(): void
    {
        $this->post('/armenian-payments/IDRAM/callback')->assertNotFound();
        $this->post('/armenian-payments/idram.evil/callback')->assertNotFound();
        $this->get('/armenian-payments/idram$bad/return')->assertNotFound();
    }

    public function test_dispatched_event_payloads_are_redacted_and_return_rejects_mismatched_gateway_order_id(): void
    {
        Event::fake();

        $manager = $this->app->make(PaymentManager::class);
        $fake = $manager->fake(new FakeDriver('idram'));
        $fake->willReturnCallbackResult(new TransactionResult(
            verified: true,
            status: TransactionStatus::Completed,
            gatewayOrderId: 'ORD-777',
            amount: 1000.0,
            currency: 'AMD',
            driver: 'idram',
        ));

        $this->post('/armenian-payments/idram/callback', [
            'ORDER' => 'ORD-777',
            'EDP_CHECKSUM' => 'super-secret-checksum',
            'password' => 'secret-pass',
            'Authorization' => 'Bearer top-secret-bearer',
        ])->assertOk();

        Event::assertDispatched(PaymentSucceeded::class, function (PaymentSucceeded $event): bool {
            return ($event->payload['EDP_CHECKSUM'] ?? null) === '[REDACTED]'
                && ($event->payload['password'] ?? null) === '[REDACTED]'
                && ($event->payload['Authorization'] ?? null) === '[REDACTED]';
        });

        // Return with mismatched gatewayOrderId vs signed ap_order MUST be rejected.
        $signer = $this->app->make(ReturnUrlSigner::class);
        $signedUrl = $signer->sign('/armenian-payments/idram/return', 'ORD-EXPECTED', 'idram');

        $this->get($signedUrl)->assertStatus(400)->assertContent('INVALID');
        Event::assertDispatched(PaymentFailed::class, function (PaymentFailed $event): bool {
            return str_contains($event->result->message, 'does not match signed return order ID')
                && ($event->payload[ReturnUrlSigner::PARAM_SIGNATURE] ?? null) === '[REDACTED]';
        });

        $manager->clearFake();
    }
}
