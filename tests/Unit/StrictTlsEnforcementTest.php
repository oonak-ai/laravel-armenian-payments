<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Factory as HttpFactory;
use OonaTools\ArmenianPayments\Data\CheckoutRequest;
use OonaTools\ArmenianPayments\Data\TransactionReference;
use OonaTools\ArmenianPayments\Drivers\AcbaWay4\AcbaWay4Driver;
use OonaTools\ArmenianPayments\Drivers\AmeriaVpos\AmeriaVposDriver;
use OonaTools\ArmenianPayments\Drivers\ArcaIpay\AraratBankDriver;
use OonaTools\ArmenianPayments\Drivers\FastShift\FastShiftDriver;
use OonaTools\ArmenianPayments\Drivers\Ineco\InecoDriver;
use PHPUnit\Framework\TestCase;

final class StrictTlsEnforcementTest extends TestCase
{
    public function test_all_http_drivers_enforce_strict_tls_verify_true(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode(['ResponseCode' => 1, 'PaymentID' => 'P1'])),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode(['errorCode' => '0', 'orderId' => 'I1', 'formUrl' => 'https://pg.inecoecom.am/f'])),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode(['errorCode' => '0', 'orderId' => 'A1', 'formUrl' => 'https://ipay.arca.am/f'])),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode(['status' => 'OK', 'data' => ['redirect_url' => 'https://fastshift.am/p']])),
            new Psr7Response(200, ['Content-Type' => 'text/plain'], 'ACTION=3&RC=-1'),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $http = new class ($stack) extends HttpFactory {
            public function __construct(private readonly HandlerStack $stack)
            {
                parent::__construct();
            }

            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->withOptions(['handler' => $this->stack]);
            }
        };

        $req = new CheckoutRequest(orderId: 101, amount: 1000, currency: 'AMD', returnUrl: 'https://shop.am/r');

        // Even if someone tries passing sslverify=false / verify=false in config, drivers MUST enforce verify=true.
        (new AmeriaVposDriver(['verify' => false, 'sslverify' => false, 'test' => ['client_id' => 'c', 'username' => 'u', 'password' => 'p']], 'test', 30, $http))->checkout($req);
        (new InecoDriver(['verify' => false, 'test' => ['username' => 'u', 'password' => 'p']], 'test', 30, $http))->checkout($req);
        (new AraratBankDriver(['verify' => false, 'test' => ['username' => 'u', 'password' => 'p']], 'test', 30, $http))->checkout($req);
        (new FastShiftDriver(['verify' => false, 'test' => ['bearer_token' => 't']], 'test', 30, $http))->checkout($req);
        (new AcbaWay4Driver(['verify' => false, 'test' => ['merchant_id' => 'm', 'terminal_id' => '12345678', 'secret_key' => 'secret123']], 'test', 30, $http))->capture(
            new TransactionReference(gatewayOrderId: '000101', intRef: 'INT1', rrn: 'RRN1', amount: 1000, currency: 'AMD'),
            1000.0,
        );

        $this->assertCount(5, $history);
        foreach ($history as $index => $transaction) {
            $this->assertTrue(
                $transaction['options']['verify'] ?? false,
                sprintf('HTTP request #%d did not enforce Guzzle verify=true TLS option.', $index),
            );
            $this->assertFalse(
                $transaction['options']['allow_redirects'] ?? true,
                sprintf('HTTP request #%d did not enforce Guzzle allow_redirects=false option.', $index),
            );
        }
    }

    public function test_all_drivers_reject_invalid_base_urls_unsafe_redirect_urls_and_redact_exceptions(): void
    {
        $badUrls = [
            'http://bank.am/api',
            'https://user:pass@bank.am/api',
            'https://bank.am/api?foo=1',
            'https://bank.am/api#frag',
            'https://bank.am\\api',
            "https://bank.am/api\n",
        ];

        $req = new CheckoutRequest(orderId: 101, amount: 1000, currency: 'AMD', returnUrl: 'https://shop.am/r');

        foreach ($badUrls as $badUrl) {
            $http = new HttpFactory();
            $http->fake();

            $this->assertFalse((new AmeriaVposDriver(['test' => ['base_url' => $badUrl, 'client_id' => 'c', 'username' => 'u', 'password' => 'p']], 'test', 30, $http))->checkout($req)->success);
            $this->assertFalse((new InecoDriver(['test' => ['base_url' => $badUrl, 'username' => 'u', 'password' => 'p']], 'test', 30, $http))->checkout($req)->success);
            $this->assertFalse((new AraratBankDriver(['test' => ['base_url' => $badUrl, 'username' => 'u', 'password' => 'p']], 'test', 30, $http))->checkout($req)->success);
            $this->assertFalse((new FastShiftDriver(['test' => ['base_url' => $badUrl, 'bearer_token' => 't']], 'test', 30, $http))->checkout($req)->success);
            $this->assertFalse((new AcbaWay4Driver(['test' => ['gateway_url' => $badUrl, 'merchant_id' => '123', 'terminal_id' => '12345678', 'secret_key' => 'secret']], 'test', 30, $http))->checkout($req)->success);

            $http->assertNothingSent();
        }

        // Non-HTTPS or userinfo formUrl from ArCa / Ineco must be rejected.
        $httpArca = new HttpFactory();
        $httpArca->fake(['*' => $httpArca->response(['errorCode' => '0', 'orderId' => 'A1', 'formUrl' => 'http://evil.am/pay'], 200)]);
        $arcaRes = (new AraratBankDriver(['test' => ['username' => 'u', 'password' => 'p']], 'test', 30, $httpArca))->checkout($req);
        $this->assertFalse($arcaRes->success);
        $this->assertSame('invalid_redirect_url', $arcaRes->errorCode);

        $httpIneco = new HttpFactory();
        $httpIneco->fake(['*' => $httpIneco->response(['errorCode' => '0', 'orderId' => 'I1', 'formUrl' => 'https://user:pass@pg.inecoecom.am/pay'], 200)]);
        $inecoRes = (new InecoDriver(['test' => ['username' => 'u', 'password' => 'p']], 'test', 30, $httpIneco))->checkout($req);
        $this->assertFalse($inecoRes->success);
        $this->assertSame('invalid_redirect_url', $inecoRes->errorCode);

        // Exception messages leaking Bearer / userinfo / password must be redacted across drivers.
        $httpFail = new HttpFactory();
        $httpFail->fake(static function (): never {
            throw new \RuntimeException('Failed connecting to https://admin:s3cr3t@bank.am/api?password=pw999&token=tk888 with Bearer tok_secret_123');
        });

        $drivers = [
            (new AmeriaVposDriver(['test' => ['client_id' => 'c', 'username' => 'u', 'password' => 'p']], 'test', 30, $httpFail))->checkout($req)->errorMessage,
            (new InecoDriver(['test' => ['username' => 'u', 'password' => 'p']], 'test', 30, $httpFail))->checkout($req)->errorMessage,
            (new AraratBankDriver(['test' => ['username' => 'u', 'password' => 'p']], 'test', 30, $httpFail))->checkout($req)->errorMessage,
            (new FastShiftDriver(['test' => ['bearer_token' => 't']], 'test', 30, $httpFail))->checkout($req)->errorMessage,
            (new AcbaWay4Driver(['test' => ['merchant_id' => '123', 'terminal_id' => '12345678', 'secret_key' => 'secret']], 'test', 30, $httpFail))
                ->capture(new TransactionReference(gatewayOrderId: '000101', intRef: 'INT1', rrn: 'RRN1', amount: 1000, currency: 'AMD'), 1000.0)->message,
        ];

        foreach ($drivers as $msg) {
            foreach (['s3cr3t', 'pw999', 'tk888', 'tok_secret_123'] as $secret) {
                $this->assertStringNotContainsString($secret, $msg);
            }
        }
    }
}
