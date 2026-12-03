<?php

namespace Tests\unit;

use PHPUnit\Framework\TestCase;

/**
 * 金额精度回归测试
 * 覆盖经验 #33：浮点累加差一分——用字符串转最小单位，杜绝 float 中转
 */
final class MoneyHelperTest extends TestCase
{
    public function testDecimalToMinor(): void
    {
        $this->assertSame(1005, money_minor('10.05'));
        $this->assertSame(1, money_minor('0.01'));
        $this->assertSame(64800, money_minor('648.00'));
    }

    public function testFloatPitfallAvoided(): void
    {
        // 0.1 + 0.2 = 0.30000000000000004 的陷阱，用整数最小单位就不会出现
        $sum = money_minor('0.10') + money_minor('0.20');
        $this->assertSame(30, $sum);
        $this->assertSame('0.30', money_major($sum));
    }

    public function testZeroScaleCurrency(): void
    {
        // 日元无小数位
        $this->assertSame(1000, money_minor('1000', 0));
        $this->assertSame('1000', money_major(1000, 0));
    }

    public function testInvalidFormatThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        money_minor('10.0.5');
    }

    public function testMaskSecret(): void
    {
        $this->assertSame('abcd****efgh', mask_secret('abcd1234efgh'));
        $this->assertSame('****', mask_secret('1234'));
    }
}
