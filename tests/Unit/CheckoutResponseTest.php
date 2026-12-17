<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use InvalidArgumentException;
use OonaTools\ArmenianPayments\Data\CheckoutResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutResponseTest extends TestCase
{
    public function test_to_html_form_renders_valid_https_post_and_get_forms(): void
    {
        $postResponse = CheckoutResponse::formPost(
            formAction: 'https://mpi.acba.am/cgi-bin/cgi_link',
            formFields: ['ORDER' => '000042', 'AMOUNT' => '1500.00'],
            gatewayOrderId: '000042',
        );

        $html = $postResponse->toHtmlForm(autoSubmit: false);
        $this->assertStringContainsString('method="POST"', $html);
        $this->assertStringContainsString('action="https://mpi.acba.am/cgi-bin/cgi_link"', $html);
        $this->assertStringContainsString('name="ORDER" value="000042"', $html);

        $getResponse = new CheckoutResponse(
            success: true,
            flow: CheckoutResponse::FLOW_FORM_POST,
            gatewayOrderId: '000042',
            formAction: 'https://banking.idram.am/Payment/GetPayment',
            formMethod: 'get',
            formFields: ['EDP_BILL_NO' => '42'],
        );

        $getHtml = $getResponse->toHtmlForm(autoSubmit: false);
        $this->assertStringContainsString('method="GET"', $getHtml);
    }

    #[DataProvider('unsafeFormActionProvider')]
    public function test_to_html_form_rejects_non_https_or_unsafe_form_actions(string $unsafeAction): void
    {
        $response = CheckoutResponse::formPost(
            formAction: $unsafeAction,
            formFields: ['ORDER' => '000042'],
            gatewayOrderId: '000042',
        );

        $this->expectException(InvalidArgumentException::class);
        $response->toHtmlForm();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeFormActionProvider(): array
    {
        return [
            'javascript scheme' => ['javascript:alert(1)'],
            'javascript uppercase' => ['JAVASCRIPT:alert(document.cookie)'],
            'javascript with whitespace' => ['  javascript:alert(1)'],
            'data uri' => ['data:text/html,<script>alert(1)</script>'],
            'vbscript scheme' => ['vbscript:msgbox(1)'],
            'insecure http' => ['http://mpi.acba.am/cgi-bin/cgi_link'],
            'protocol relative' => ['//evil.example/steal'],
            'missing scheme' => ['/cgi-bin/cgi_link'],
            'https without host' => ['https:///path'],
            'control char injection' => ["https://mpi.acba.am/pay\r\nX-Injected: 1"],
        ];
    }

    public function test_to_html_form_rejects_disallowed_http_methods(): void
    {
        foreach (['PUT', 'DELETE', 'PATCH', 'POST" onsubmit="alert(1)'] as $badMethod) {
            $response = new CheckoutResponse(
                success: true,
                flow: CheckoutResponse::FLOW_FORM_POST,
                gatewayOrderId: '000042',
                formAction: 'https://mpi.acba.am/cgi-bin/cgi_link',
                formMethod: $badMethod,
                formFields: ['ORDER' => '000042'],
            );

            try {
                $response->toHtmlForm();
                $this->fail(sprintf('Expected InvalidArgumentException for formMethod "%s".', $badMethod));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
