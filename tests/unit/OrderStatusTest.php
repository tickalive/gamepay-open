<?php

namespace Tests\unit;

use app\service\order\OrderStatus;
use PHPUnit\Framework\TestCase;

/**
 * 状态机回归测试
 * 覆盖 #03 UNKNOWN 态 / #34 终态被改写 / 乱序回调
 */
final class OrderStatusTest extends TestCase
{
    public function testUnknownIsNotPaid(): void
    {
        // 超时 UNKNOWN 绝不能发货
        $this->assertFalse(OrderStatus::isPaid(OrderStatus::UNKNOWN));
        $this->assertTrue(OrderStatus::isPaid(OrderStatus::SUCCESS));
    }

    public function testPayingCanGoToUnknown(): void
    {
        $this->assertTrue(OrderStatus::canTransition(OrderStatus::PAYING, OrderStatus::UNKNOWN));
        $this->assertTrue(OrderStatus::canTransition(OrderStatus::UNKNOWN, OrderStatus::SUCCESS));
    }

    public function testCannotRetryFromUnknownDirectly(): void
    {
        // UNKNOWN 只能被主动查询收敛，不能直接再 PAYING（防双充）
        $this->assertFalse(OrderStatus::canTransition(OrderStatus::UNKNOWN, OrderStatus::PAYING));
    }

    public function testTerminalStatesCannotChange(): void
    {
        $this->assertTrue(OrderStatus::isTerminal(OrderStatus::REFUNDED));
        $this->assertTrue(OrderStatus::isTerminal(OrderStatus::DISPUTED));
        $this->assertTrue(OrderStatus::isTerminal(OrderStatus::FAILED));
        // REFUNDED 不能再改回 SUCCESS（#34 乱序保护）
        $this->assertFalse(OrderStatus::canTransition(OrderStatus::REFUNDED, OrderStatus::SUCCESS));
        // 终态没有任何后继：不能作为起点迁移出去
        foreach (OrderStatus::all() as $target) {
            $this->assertFalse(OrderStatus::canTransition(OrderStatus::REFUNDED, $target));
            $this->assertFalse(OrderStatus::canTransition(OrderStatus::DISPUTED, $target));
        }
    }

    public function testPredecessorsForSuccess(): void
    {
        $preds = OrderStatus::predecessorsFor(OrderStatus::SUCCESS);
        // 构造 CAS: WHERE status IN (PAYING, UNKNOWN)
        $this->assertContains(OrderStatus::PAYING, $preds);
        $this->assertContains(OrderStatus::UNKNOWN, $preds);
        $this->assertNotContains(OrderStatus::FAILED, $preds);
    }

    public function testRefundChainIsUnidirectional(): void
    {
        $this->assertTrue(OrderStatus::canTransition(OrderStatus::SUCCESS, OrderStatus::REFUNDING));
        $this->assertTrue(OrderStatus::canTransition(OrderStatus::REFUNDING, OrderStatus::REFUNDED));
        $this->assertFalse(OrderStatus::canTransition(OrderStatus::REFUNDING, OrderStatus::SUCCESS));
    }
}
