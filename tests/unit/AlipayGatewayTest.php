<?php

namespace Tests\unit;

use app\service\gateway\Adapter\AlipayGateway;
use app\service\gateway\NotifyData;
use app\service\gateway\PurchaseRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * 支付宝适配器回归测试（运行时生成 RSA 密钥对，RSA2 签名/验签真实跑）
 */
final class AlipayGatewayTest extends TestCase
{
    private string $privateKey = '';
    private string $publicKey = '';

    protected function setUp(): void
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $exported = '';
        openssl_pkey_export($res, $exported); // by-ref 必须指向已初始化变量
        $this->privateKey = $exported;
        $details = openssl_pkey_get_details($res);
        $this->publicKey = $details['key'];
    }

    private function gateway(array $responses): AlipayGateway
    {
        $mock = new MockHandler($responses);
        $http = new Client(['handler' => HandlerStack::create($mock)]);
        return new AlipayGateway('app-id', $this->privateKey, $this->publicKey, $http, true);
    }

    public function testPurchaseSignsRequest(): void
    {
        $captured = [];
        $history = \GuzzleHttp\Middleware::history($captured);
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'alipay_trade_wap_pay_response' => ['code' => '10000', 'trade_no' => 'ALI-1'],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push($history);
        $http = new Client(['handler' => $stack]);
        $gateway = new AlipayGateway('app-id', $this->privateKey, $this->publicKey, $http, true);

        $req = new PurchaseRequest('20261203040000002', 100, 'CNY', '测试商品', 'https://r', 'https://n');
        $resp = $gateway->purchase($req);
        $this->assertTrue($resp->success);
        $this->assertSame('ALI-1', $resp->channelTradeNo);
        // 请求必须带签名
        parse_str((string)$captured[0]['request']->getBody(), $sent);
        $this->assertArrayHasKey('sign', $sent);
        $this->assertSame('RSA2', $sent['sign_type']);
    }

    public function testVerifyNotifyWithValidSignature(): void
    {
        $gateway = $this->gateway([]);
        // 构造合法的支付宝回调：用私钥签待签串
        $params = [
            'out_trade_no' => '20261203040000002',
            'trade_no' => 'ALI-2',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
            'currency' => 'CNY',
            'notify_time' => date('Y-m-d H:i:s'),
        ];
        $params['sign'] = $this->signParams($params);
        $raw = http_build_query($params);
        $this->assertTrue($gateway->verifyNotifyRaw($raw, []));
    }

    public function testVerifyNotifyRejectsTamperedAmount(): void
    {
        $gateway = $this->gateway([]);
        $params = [
            'out_trade_no' => 'O3',
            'trade_no' => 'ALI-3',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
        ];
        $params['sign'] = $this->signParams($params);
        // 篡改金额后签名对不上（#31 改金额攻击）
        $params['total_amount'] = '648.00';
        $raw = http_build_query($params);
        $this->assertFalse($gateway->verifyNotifyRaw($raw, []));
    }

    public function testParseNotifyMapsStatus(): void
    {
        $gateway = $this->gateway([]);
        $raw = http_build_query([
            'out_trade_no' => 'O4',
            'trade_no' => 'ALI-4',
            'trade_status' => 'TRADE_FINISHED',
            'total_amount' => '10.05',
            'currency' => 'CNY',
        ]);
        $event = $gateway->parseNotify($raw, []);
        $this->assertSame(NotifyData::EVT_PAY_SUCCESS, $event->eventType);
        $this->assertSame(1005, $event->amountMinor);
    }

    /** 用测试私钥对待签串签名（与适配器 buildSignString 规则一致） */
    private function signParams(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $parts[] = $k . '=' . $v;
        }
        openssl_sign(implode('&', $parts), $sign, $this->privateKey, OPENSSL_ALGO_SHA256);
        return base64_encode($sign);
    }
}
