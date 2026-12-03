<?php

namespace Tests\unit;

use app\service\order\TradeNoGenerator;
use PHPUnit\Framework\TestCase;

/**
 * 分段单号回归测试
 * 覆盖 #21 跨天序列原子性 / #04 大整数精度 / 单号解析
 *
 * 测试用假的 Redis eval 回调模拟 INCR，验证 Lua 脚本被正确调用、序列正确拼装。
 */
final class TradeNoGeneratorTest extends TestCase
{
    private function makeGenerator(array &$counters, int $shard = 3): TradeNoGenerator
    {
        $redisCall = function (string $script, array $keys, array $args) use (&$counters): int {
            $this->assertStringContainsString('INCR', $script);
            $this->assertStringContainsString('EXPIRE', $script); // 取日期+INCR+过期在同一 Lua
            $key = $keys[0];
            $counters[$key] = ($counters[$key] ?? 0) + 1;
            return $counters[$key];
        };
        return new TradeNoGenerator($shard, $redisCall, 'Asia/Shanghai');
    }

    public function testSequenceAndFormat(): void
    {
        $counters = [];
        $gen = $this->makeGenerator($counters);
        $no1 = $gen->next('04');
        $no2 = $gen->next('04');

        $this->assertMatchesRegularExpression('/^\d{17}$/', $no1);
        $p1 = TradeNoGenerator::parse($no1);
        $p2 = TradeNoGenerator::parse($no2);
        $this->assertSame($p1['business_line'], '04');
        $this->assertSame($p1['shard'], 3);
        $this->assertSame($p1['sequence'] + 1, $p2['sequence']); // 序列递增
        $this->assertSame($p1['date'], $p2['date']);
    }

    public function testDifferentBusinessLineHasSeparateSequence(): void
    {
        $counters = [];
        $gen = $this->makeGenerator($counters);
        $a = TradeNoGenerator::parse($gen->next('01'));
        $b = TradeNoGenerator::parse($gen->next('02'));
        // 不同业务线各自从 1 开始
        $this->assertSame(1, $a['sequence']);
        $this->assertSame(1, $b['sequence']);
    }

    public function testInvalidBusinessLineThrows(): void
    {
        $counters = [];
        $gen = $this->makeGenerator($counters);
        $this->expectException(\InvalidArgumentException::class);
        $gen->next('abc');
    }

    public function testParseInvalidReturnsNull(): void
    {
        $this->assertNull(TradeNoGenerator::parse('not-a-number'));
    }

    public function testShardRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TradeNoGenerator(10, fn() => 1);
    }
}
