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
}
