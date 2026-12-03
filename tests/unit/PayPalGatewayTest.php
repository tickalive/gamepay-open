<?php

namespace Tests\unit;

use app\service\gateway\Adapter\PayPalGateway;
use app\service\gateway\PurchaseRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * PayPal 适配器回归测试（MockHandler，不打真实网络）
 */
final class PayPalGatewayTest extends TestCase
{
    private function gateway(array $responses, bool $sandbox = true): PayPalGateway
    {
        $mock = new MockHandler($responses);
        $http = new Client(['handler' => HandlerStack::create($mock)]);
        return new PayPalGateway('client_id', 'secret', $http, $sandbox, 'webhook-id-123');
    }

    private function purchaseReq(): PurchaseRequest
    {
        return new PurchaseRequest(
            outTradeNo: '20261203040000001',
            amountMinor: 64800,
            currency: 'USD',
            subject: 'Test Gems',
            returnUrl: 'https://example.com/return',
            notifyUrl: 'https://example.com/notify',
        );
    }

    public function testPurchaseFlow(): void
    {
        $gateway = $this->gateway([
            new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 3600])),
            new Response(200, [], json_encode([
                'id' => 'ORDER-123',
                'status' => 'CREATED',
                'links' => [['rel' => 'approve', 'href' => 'https://sandbox.paypal.com/approve']],
            ])),
        ]);
        $resp = $gateway->purchase($this->purchaseReq());
        $this->assertTrue($resp->success);
        $this->assertSame('ORDER-123', $resp->channelTradeNo);
        $this->assertSame('https://sandbox.paypal.com/approve', $resp->redirectUrl);
    }

    public function testPurchaseUsesIdempotencyKey(): void
    {
        // 验证 PayPal-Request-Id 头用了业务订单号，不是浏览器 request_id（#10）
        $captured = [];
        $history = \GuzzleHttp\Middleware::history($captured);
        $mock = new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 3600])),
            new Response(200, [], json_encode(['id' => 'O1', 'links' => []])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push($history);
        $http = new Client(['handler' => $stack]);
        $gateway = new PayPalGateway('id', 'secret', $http, true, 'wh');
        $gateway->purchase($this->purchaseReq());
        $orderReq = $captured[1]['request'];
        $this->assertSame('20261203040000001', $orderReq->getHeaderLine('PayPal-Request-Id'));
    }

    public function testAmountConvertedToMajor(): void
    {
        // 64800 分应传 "648.00"，且用字符串避免浮点（#33）
        $captured = [];
        $history = \GuzzleHttp\Middleware::history($captured);
        $mock = new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 3600])),
            new Response(200, [], json_encode(['id' => 'O2', 'links' => []])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push($history);
        $http = new Client(['handler' => $stack]);
        $gateway = new PayPalGateway('id', 'secret', $http, true, 'wh');
        $gateway->purchase($this->purchaseReq());
        $body = json_decode((string)$captured[1]['request']->getBody(), true);
        $this->assertSame('648.00', $body['purchase_units'][0]['amount']['value']);
    }

    public function testParseNotifyPaySuccess(): void
    {
        $gateway = $this->gateway([]);
        $raw = json_encode([
            'id' => 'evt-1',
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'create_time' => '2026-12-03T08:00:00Z',
            'resource' => [
                'id' => 'CAP-1',
                'reference_id' => '20261203040000001',
                'amount' => ['value' => '648.00', 'currency_code' => 'USD'],
            ],
        ]);
        $event = $gateway->parseNotify($raw, []);
        $this->assertSame('evt-1', $event->eventId);
        $this->assertSame(\app\service\gateway\NotifyData::EVT_PAY_SUCCESS, $event->eventType);
        $this->assertSame(64800, $event->amountMinor);
        $this->assertSame('USD', $event->currency);
    }

    public function testVerifyNotifySuccess(): void
    {
        $gateway = $this->gateway([
            new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 3600])),
            new Response(200, [], json_encode(['verification_status' => 'SUCCESS'])),
        ]);
        $headers = [
            'PAYPAL-TRANSMISSION-ID' => 'tid',
            'PAYPAL-TRANSMISSION-TIME' => '2026-12-03T08:00:00Z',
            'PAYPAL-TRANSMISSION-SIG' => 'sig',
            'PAYPAL-CERT-URL' => 'https://cert',
            'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
        ];
        $this->assertTrue($gateway->verifyNotifyRaw('{"id":"evt"}', $headers));
    }

    public function testVerifyNotifyRejectsMissingHeaders(): void
    {
        $gateway = $this->gateway([]);
        $this->assertFalse($gateway->verifyNotifyRaw('{"id":"evt"}', []));
    }
}
