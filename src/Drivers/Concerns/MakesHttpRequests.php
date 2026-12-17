<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Drivers\Concerns;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;

/**
 * Shared HTTP client & utility helpers for payment drivers.
 *
 * Security invariant: ALWAYS enforces strict TLS certificate verification
 * (`verify => true`) and disables HTTP redirect following (`allow_redirects => false`)
 * on every outbound gateway request.
 */
trait MakesHttpRequests
{
    protected HttpFactory $http;
    protected int $httpTimeout;
    protected string $defaultEnvironment;

    /** @var array<string, mixed> */
    protected array $config;

    protected function newSecureHttpRequest(): PendingRequest
    {
        return $this->http
            ->timeout(max(10, $this->httpTimeout))
            ->withOptions([
                'verify' => true,
                'allow_redirects' => false,
            ]);
    }

    protected function resolveEnvironment(?string $override = null): string
    {
        $env = $override !== null && trim($override) !== ''
            ? strtolower(trim($override))
            : strtolower(trim($this->defaultEnvironment));

        return $env === 'live' ? 'live' : 'test';
    }

    protected function sanitizeText(string $text): string
    {
        $stripped = strip_tags($text);
        $normalized = (string) preg_replace('/[\r\n\t]+/', ' ', trim($stripped));

        return trim((string) preg_replace('/\s{2,}/', ' ', $normalized));
    }

    /**
     * @param array<string, string> $params
     */
    protected function appendQueryParams(string $url, array $params): string
    {
        $fragment = '';
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $fragment = substr($url, $hashPos);
            $url = substr($url, 0, $hashPos);
        }

        $existingQuery = '';
        $base = $url;
        $qPos = strpos($url, '?');
        if ($qPos !== false) {
            $base = substr($url, 0, $qPos);
            $existingQuery = substr($url, $qPos + 1);
        }

        $merged = [];
        if ($existingQuery !== '') {
            parse_str($existingQuery, $merged);
        }

        foreach ($params as $key => $value) {
            $merged[$key] = $value;
        }

        return $base . '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string>         $keys
     */
    protected function extractField(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key]) && trim((string) $payload[$key]) !== '') {
                return trim((string) $payload[$key]);
            }
        }

        return '';
    }
}
