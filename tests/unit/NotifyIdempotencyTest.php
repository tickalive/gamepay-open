<?php

namespace Tests\unit;

use app\service\notify\NotifyIdempotency;
use PHPUnit\Framework\TestCase;

/**
 * 回调幂等回归测试
 * 覆盖 #25 重复通知 / 并发抢占
 */
final class NotifyIdempotencyTest extends TestCase
{
    /** 简易内存 SETNX 模拟 */
    private function makeIdempotency(array &$store): NotifyIdempotency
    {
        $redisCall = function (string $script, array $keys, array $args) use (&$store): int {
            $key = $keys[0];
            if (str_contains($script, 'DEL')) {
                unset($store[$key]);
                return 1;
            }
            // SET NX
            if (isset($store[$key])) {
                return 0;
            }
            $store[$key] = 1;
            return 1;
        };
        return new NotifyIdempotency($redisCall);
    }

    public function testFirstClaimWins(): void
    {
        $store = [];
        $idem = $this->makeIdempotency($store);
        $this->assertTrue($idem->claim('paypal', 'evt_123'));
        $this->assertFalse($idem->claim('paypal', 'evt_123')); // 重复到达被忽略
    }

    public function testDifferentEventsIndependent(): void
    {
        $store = [];
        $idem = $this->makeIdempotency($store);
        $this->assertTrue($idem->claim('paypal', 'evt_1'));
        $this->assertTrue($idem->claim('paypal', 'evt_2'));
        $this->assertTrue($idem->claim('alipay', 'evt_1')); // 不同通道同事件ID不冲突
    }

    public function testReleaseAllowsRetry(): void
    {
        $store = [];
        $idem = $this->makeIdempotency($store);
        $this->assertTrue($idem->claim('paypal', 'evt_1'));
        $idem->release('paypal', 'evt_1'); // 处理失败释放
        $this->assertTrue($idem->claim('paypal', 'evt_1')); // 可以重新抢占
    }
}
