<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Data;

final class CheckoutResponse
{
    public const FLOW_REDIRECT = 'redirect';
    public const FLOW_FORM_POST = 'form_post';

    /**
     * @param array<string, string> $formFields
     * @param array<string, mixed>  $raw
     */
    public function __construct(
        public readonly bool $success,
        public readonly string $flow = self::FLOW_REDIRECT,
        public readonly string $gatewayOrderId = '',
        public readonly string $redirectUrl = '',
        public readonly string $formAction = '',
        public readonly string $formMethod = 'POST',
        public readonly array $formFields = [],
        public readonly string $trtype = '',
        public readonly string $intRef = '',
        public readonly string $errorCode = '',
        public readonly string $errorMessage = '',
        public readonly array $raw = [],
    ) {
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function redirect(
        string $redirectUrl,
        string $gatewayOrderId,
        string $intRef = '',
        string $trtype = '',
        array $raw = [],
    ): self {
        return new self(
            success: true,
            flow: self::FLOW_REDIRECT,
            gatewayOrderId: $gatewayOrderId,
            redirectUrl: $redirectUrl,
            trtype: $trtype,
            intRef: $intRef,
            raw: $raw,
        );
    }

    /**
     * @param array<string, string> $formFields
     * @param array<string, mixed>  $raw
     */
    public static function formPost(
        string $formAction,
        array $formFields,
        string $gatewayOrderId,
        string $trtype = '',
        array $raw = [],
    ): self {
        return new self(
            success: true,
            flow: self::FLOW_FORM_POST,
            gatewayOrderId: $gatewayOrderId,
            formAction: $formAction,
            formMethod: 'POST',
            formFields: $formFields,
            trtype: $trtype,
            raw: $raw,
        );
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function failure(
        string $message,
        string $code = '',
        array $raw = [],
    ): self {
        return new self(
            success: false,
            errorCode: $code,
            errorMessage: $message,
            raw: $raw,
        );
    }

    public function isRedirect(): bool
    {
        return $this->success && $this->flow === self::FLOW_REDIRECT && $this->redirectUrl !== '';
    }

    public function isFormPost(): bool
    {
        return $this->success && $this->flow === self::FLOW_FORM_POST && $this->formAction !== '';
    }

    /**
     * Render a UTF-8 HTML form for form_post gateways (ACBA WAY4, Idram, Telcell).
     *
     * Security invariant: strictly requires an `https://` action URL with a non-empty host
     * and restricts `formMethod` to `POST` or `GET` to prevent `javascript:` / `data:` XSS.
     *
     * @throws \InvalidArgumentException When formAction is not an https:// URL or formMethod is not POST/GET.
     */
    public function toHtmlForm(
        bool $autoSubmit = true,
        string $formId = 'armenian-payments-checkout-form',
        string $submitLabel = 'Continue to Payment',
    ): string {
        if (! $this->isFormPost()) {
            return '';
        }

        $trimmedAction = trim($this->formAction);
        $parsedUrl = parse_url($trimmedAction);
        $scheme = is_array($parsedUrl) && isset($parsedUrl['scheme']) ? strtolower((string) $parsedUrl['scheme']) : '';
        $host = is_array($parsedUrl) && isset($parsedUrl['host']) ? trim((string) $parsedUrl['host']) : '';

        if ($scheme !== 'https' || $host === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmedAction) === 1) {
            throw new \InvalidArgumentException('Checkout form action URL must be a valid https:// URL.');
        }

        $method = strtoupper(trim($this->formMethod));
        if (! in_array($method, ['POST', 'GET'], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported checkout form method "%s". Only POST and GET are allowed.', $this->formMethod));
        }

        $safeId = htmlspecialchars($formId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeAction = htmlspecialchars($trimmedAction, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMethod = htmlspecialchars($method, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLabel = htmlspecialchars($submitLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $inputs = [];
        foreach ($this->formFields as $name => $value) {
            $safeName = htmlspecialchars((string) $name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeValue = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $inputs[] = sprintf('    <input type="hidden" name="%s" value="%s">', $safeName, $safeValue);
        }

        $html = sprintf(
            "<form id=\"%s\" method=\"%s\" action=\"%s\" accept-charset=\"UTF-8\">\n%s\n    <noscript><button type=\"submit\">%s</button></noscript>\n</form>",
            $safeId,
            $safeMethod,
            $safeAction,
            implode("\n", $inputs),
            $safeLabel,
        );

        if ($autoSubmit) {
            $jsId = json_encode($formId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            $html .= "\n<script>document.getElementById(" . $jsId . ").submit();</script>";
        }

        return $html;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'flow' => $this->flow,
            'gateway_order_id' => $this->gatewayOrderId,
            'redirect_url' => $this->redirectUrl,
            'form_action' => $this->formAction,
            'form_method' => $this->formMethod,
            'form_fields' => $this->formFields,
            'trtype' => $this->trtype,
            'int_ref' => $this->intRef,
            'error_code' => $this->errorCode,
            'error_message' => $this->errorMessage,
        ];
    }
}
