<?php

namespace Tests\Feature;

use app\service\gateway\Adapter\AlipayGateway;
use app\service\gateway\PurchaseRequest;
use app\service\notify\NotifyIdempotency;
use app\service\notify\NotifyResult;
use app\service\notify\NotifyService;
use app\service\notify\OrderStoreInterface;
use app\service\notify\SignatureVerifier;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;

/**
 * 回调编排链路测试（端到端：验签→幂等→业务校验→状态流转）
 */
final class NotifyServiceTest extends TestCase
{
    private string $privateKey = '';
    private string $publicKey = '';
    private MemoryOrderStore $store;

    protected function setUp(): void
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $exported = '';
        openssl_pkey_export($res, $exported);
        $this->privateKey = $exported;
        $this->publicKey = openssl_pkey_get_details($res)['key'];
        $this->store = new MemoryOrderStore();
        // 支付回调到达时订单通常处于 PAYING（已发起支付），CAS 前驱含 PAYING/UNKNOWN
        $this->store->seed('20261203040000002', 100, 'CNY', 'PAYING');
    }

    private function gateway(): AlipayGateway
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);
        return new AlipayGateway('app-id', $this->privateKey, $this->publicKey, $http, true);
    }

    private function service(): NotifyService
    {
        // 内存 SETNX
        $store = [];
        $redisCall = function (string $script, array $keys, array $args) use (&$store): int {
            $key = $keys[0];
            if (str_contains($script, 'DEL')) {
                unset($store[$key]);
                return 1;
            }
            if (isset($store[$key])) {
                return 0;
            }
            $store[$key] = 1;
            return 1;
        };
        return new NotifyService(
            new NotifyIdempotency($redisCall),
            new SignatureVerifier(),
            $this->store,
        );
    }

    private function validNotifyRaw(string $amount = '1.00'): string
    {
        $params = [
            'out_trade_no' => '20261203040000002',
            'trade_no' => 'ALI-X',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => $amount,
            'currency' => 'CNY',
            'notify_time' => date('Y-m-d H:i:s'),
        ];
        unset($params['sign'], $params['sign_type']);
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        openssl_sign(implode('&', $parts), $sign, $this->privateKey, OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($sign);
        return http_build_query($params);
    }

    public function testValidNotifyProcessedAndStatusUpdated(): void
    {
        $result = $this->service()->handle($this->gateway(), $this->validNotifyRaw(), []);
        $this->assertSame(NotifyResult::OK, $result->code);
        $this->assertSame('PROCESSED', $result->message);
        $this->assertSame('SUCCESS', $this->store->status('20261203040000002'));
    }

    public function testDuplicateNotifyReturnsOkButNoDoubleProcess(): void
    {
        $service = $this->service();
        $gateway = $this->gateway();
        $raw = $this->validNotifyRaw();
        $first = $service->handle($gateway, $raw, []);
        $second = $service->handle($gateway, $raw, []);
        $this->assertSame('PROCESSED', $first->message);
        $this->assertSame('DUPLICATE_IGNORED', $second->message);
        $this->assertSame(NotifyResult::OK, $second->code); // 重复也回 2xx（#25）
    }

    public function testTamperedSignatureRejected(): void
    {
        $raw = $this->validNotifyRaw();
        $raw .= '&evil=1'; // 签名外追加字段，验签失败
        $result = $this->service()->handle($this->gateway(), $raw, []);
        $this->assertSame(NotifyResult::REJECTED, $result->code);
        $this->assertSame('SIGN_INVALID', $result->message);
    }

    public function testAmountMismatchRejected(): void
    {
        // 用私钥签一个 648 元的回调（签名有效），但订单只有 1 元 → 业务校验拒绝（#31）
        $params = [
            'out_trade_no' => '20261203040000002',
            'trade_no' => 'ALI-Y',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '648.00',
            'currency' => 'CNY',
            'notify_time' => date('Y-m-d H:i:s'),
        ];
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        openssl_sign(implode('&', $parts), $sign, $this->privateKey, OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($sign);
        $result = $this->service()->handle($this->gateway(), http_build_query($params), []);
        $this->assertSame(NotifyResult::REJECTED, $result->code);
        $this->assertContains($result->message, ['AMOUNT_MISMATCH']);
        $this->assertSame('PAYING', $this->store->status('20261203040000002')); // 状态未被改
    }

    public function testUnknownOrderRejected(): void
    {
        $params = [
            'out_trade_no' => 'NOT-EXIST',
            'trade_no' => 'ALI-Z',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
            'currency' => 'CNY',
        ];
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        openssl_sign(implode('&', $parts), $sign, $this->privateKey, OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($sign);
        $result = $this->service()->handle($this->gateway(), http_build_query($params), []);
        $this->assertSame('ORDER_NOT_FOUND', $result->message);
    }
}

/**
 * 内存订单存储（测试用）
 */
final class MemoryOrderStore implements OrderStoreInterface
{
    private array $orders = [];

    public function seed(string $no, int $minor, string $currency, string $status = 'CREATED'): void
    {
        $this->orders[$no] = [
            'amount_minor' => $minor,
            'currency' => $currency,
            'status' => $status,
            'refunded_amount' => 0,
        ];
    }

    public function findByOutTradeNo(string $no): ?array
    {
        return $this->orders[$no] ?? null;
    }

    public function transition(string $no, string $target, array $predecessors): bool
    {
        if (!isset($this->orders[$no]) || !in_array($this->orders[$no]['status'], $predecessors, true)) {
            return false;
        }
        $this->orders[$no]['status'] = $target;
        return true;
    }

    public function addRefundedAmount(string $no, int $minor): bool
    {
        if (!isset($this->orders[$no])) {
            return false;
        }
        $this->orders[$no]['refunded_amount'] += $minor;
        return true;
    }

    public function status(string $no): string
    {
        return $this->orders[$no]['status'] ?? 'MISSING';
    }
}
