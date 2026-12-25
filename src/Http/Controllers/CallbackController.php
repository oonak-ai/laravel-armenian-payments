<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Http\Controllers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OonaTools\ArmenianPayments\Data\TransactionResult;
use OonaTools\ArmenianPayments\Enums\TransactionStatus;
use OonaTools\ArmenianPayments\Events\PaymentAuthorized;
use OonaTools\ArmenianPayments\Events\PaymentFailed;
use OonaTools\ArmenianPayments\Events\PaymentPending;
use OonaTools\ArmenianPayments\Events\PaymentPrecheckRequested;
use OonaTools\ArmenianPayments\Events\PaymentRefunded;
use OonaTools\ArmenianPayments\Events\PaymentSucceeded;
use OonaTools\ArmenianPayments\PaymentManager;
use OonaTools\ArmenianPayments\Support\PayloadRedactor;
use OonaTools\ArmenianPayments\Support\ReturnUrlSigner;
use Throwable;

/**
 * Optional HTTP controller for gateway server callbacks and signed browser returns.
 *
 * Only exposed when `config('armenian-payments.routes.enabled') === true`.
 */
final class CallbackController
{
    public const MAX_BODY_BYTES = 65536;

    public function __construct(
        private readonly PaymentManager $manager,
        private readonly ReturnUrlSigner $returnUrlSigner,
        private readonly Dispatcher $events,
    ) {
    }

    public function callback(Request $request, string $driver): Response
    {
        $slug = strtolower(trim($driver));
        if (! $this->manager->hasDriver($slug)) {
            return new Response('NOT FOUND', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $payload = $this->extractPayload($request);
        if ($payload === null) {
            return new Response('PAYLOAD TOO LARGE', 413, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        try {
            $result = $this->manager->driver($slug)->handleCallback($payload, 'callback');
        } catch (Throwable) {
            return new Response('ERROR', 500, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $this->dispatchEvent($slug, $result, $payload);

        return new Response(
            $result->httpReply,
            $result->httpStatus,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    public function return(Request $request, string $driver): Response
    {
        $slug = strtolower(trim($driver));
        if (! $this->manager->hasDriver($slug)) {
            return new Response('NOT FOUND', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $payload = $this->extractPayload($request);
        if ($payload === null) {
            return new Response('PAYLOAD TOO LARGE', 413, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $query = $request->query->all();
        $orderId = isset($query[ReturnUrlSigner::PARAM_ORDER]) && is_scalar($query[ReturnUrlSigner::PARAM_ORDER])
            ? trim((string) $query[ReturnUrlSigner::PARAM_ORDER])
            : '';

        if ($orderId === '' || ! $this->returnUrlSigner->verify($query, $orderId, $slug)) {
            return new Response('INVALID RETURN SIGNATURE', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        // Preserve verified signed query parameters so POST/JSON bodies cannot overwrite them.
        foreach ([
            ReturnUrlSigner::PARAM_ORDER,
            ReturnUrlSigner::PARAM_DRIVER,
            ReturnUrlSigner::PARAM_EXPIRES,
            ReturnUrlSigner::PARAM_SIGNATURE,
        ] as $signedParam) {
            if (array_key_exists($signedParam, $query)) {
                $payload[$signedParam] = $query[$signedParam];
            }
        }

        try {
            $result = $this->manager->driver($slug)->handleCallback($payload, 'return');
        } catch (Throwable) {
            return new Response('ERROR', 500, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        if ($result->gatewayOrderId !== '' && ! hash_equals($orderId, $result->gatewayOrderId)) {
            $result = TransactionResult::rejected(
                'Gateway order ID does not match signed return order ID.',
                $result->raw,
                $slug,
            );
        }

        $this->dispatchEvent($slug, $result, $payload);

        return new Response(
            $result->httpReply,
            $result->httpStatus,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /**
     * Extract query, form, and capped JSON body parameters.
     * Returns null when the raw body exceeds MAX_BODY_BYTES.
     *
     * @return array<string, mixed>|null
     */
    private function extractPayload(Request $request): ?array
    {
        $rawBody = (string) $request->getContent();
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return null;
        }

        $payload = array_merge($request->query->all(), $request->request->all());

        $trimmed = ltrim($rawBody);
        if ($trimmed !== '' && ($request->isJson() || str_starts_with($trimmed, '{'))) {
            $decoded = json_decode($rawBody, true, 16);
            if (is_array($decoded)) {
                $payload = array_merge($payload, $decoded);
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dispatchEvent(string $driver, TransactionResult $result, array $payload): void
    {
        $redacted = PayloadRedactor::redact($payload);
        /** @var array<string, mixed> $safePayload */
        $safePayload = is_array($redacted) ? $redacted : [];

        if (! $result->verified && in_array($result->status, [
            TransactionStatus::Completed,
            TransactionStatus::Authorized,
            TransactionStatus::Refunded,
            TransactionStatus::PartiallyRefunded,
        ], true)) {
            $this->events->dispatch(new PaymentFailed($driver, $result, $safePayload));

            return;
        }

        $event = match ($result->status) {
            TransactionStatus::Completed => new PaymentSucceeded($driver, $result, $safePayload),
            TransactionStatus::Authorized => new PaymentAuthorized($driver, $result, $safePayload),
            TransactionStatus::Pending => new PaymentPending($driver, $result, $safePayload),
            TransactionStatus::PrecheckOk => new PaymentPrecheckRequested($driver, $result, $safePayload),
            TransactionStatus::Refunded, TransactionStatus::PartiallyRefunded => new PaymentRefunded($driver, $result, $safePayload),
            default => new PaymentFailed($driver, $result, $safePayload),
        };

        $this->events->dispatch($event);
    }
}
