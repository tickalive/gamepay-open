<?php

namespace Tests\unit;

use app\service\reconcile\Discrepancy;
use app\service\reconcile\LedgerEntry;
use app\service\reconcile\Reconciler;
use PHPUnit\Framework\TestCase;

/**
 * 对账器回归测试
 * 覆盖：完全对平 / 四类差异 / 整数金额精确比较 / 匹配键含币种
 */
final class ReconcilerTest extends TestCase
{
    private function entry(string $no, int $amount, string $status, string $cur = 'USD'): LedgerEntry
    {
        return new LedgerEntry($no, $amount, $cur, $status, 1700000000, '2026-11-15');
    }

    public function testBalancedLedgers(): void
    {
        $r = new Reconciler();
        $local = [$this->entry('A001', 1000, 'SUCCESS'), $this->entry('A002', 2000, 'SUCCESS')];
        $channel = [$this->entry('A002', 2000, 'SUCCESS'), $this->entry('A001', 1000, 'SUCCESS')];
        $report = $r->reconcile($local, $channel);
        $this->assertTrue($report->isBalanced());
        $this->assertSame(2, $report->matchedCount);
    }

    public function testDetectsOnlyLocal(): void
    {
        $r = new Reconciler();
        $report = $r->reconcile(
            [$this->entry('A001', 1000, 'SUCCESS')],
            []
        );
        $this->assertCount(1, $report->discrepancies);
        $this->assertSame(Discrepancy::ONLY_LOCAL, $report->discrepancies[0]->type);
    }

    public function testDetectsOnlyChannel(): void
    {
        $r = new Reconciler();
        $report = $r->reconcile(
            [],
            [$this->entry('B001', 500, 'SUCCESS')]
        );
        $this->assertSame(Discrepancy::ONLY_CHANNEL, $report->discrepancies[0]->type);
    }

    public function testDetectsAmountMismatchExactly(): void
    {
        $r = new Reconciler();
        $report = $r->reconcile(
            [$this->entry('A001', 1000, 'SUCCESS')],
            [$this->entry('A001', 999, 'SUCCESS')] // 差 1 分也要抓出
        );
        $this->assertSame(Discrepancy::AMOUNT_MISMATCH, $report->discrepancies[0]->type);
        $this->assertSame(1, $report->countByType()[Discrepancy::AMOUNT_MISMATCH]);
    }

    public function testDetectsStatusMismatch(): void
    {
        $r = new Reconciler();
        $report = $r->reconcile(
            [$this->entry('A001', 1000, 'SUCCESS')],
            [$this->entry('A001', 1000, 'REFUNDED')]
        );
        $this->assertSame(Discrepancy::STATUS_MISMATCH, $report->discrepancies[0]->type);
    }

    public function testMatchKeyIncludesCurrency(): void
    {
        $r = new Reconciler();
        // 同单号不同币种 → 视为两条不同记录
        $report = $r->reconcile(
            [$this->entry('A001', 1000, 'SUCCESS', 'USD')],
            [$this->entry('A001', 1000, 'SUCCESS', 'CNY')]
        );
        $types = array_map(fn($d) => $d->type, $report->discrepancies);
        $this->assertContains(Discrepancy::ONLY_LOCAL, $types);
        $this->assertContains(Discrepancy::ONLY_CHANNEL, $types);
    }

    public function testReportToArray(): void
    {
        $r = new Reconciler();
        $report = $r->reconcile(
            [$this->entry('A001', 1000, 'SUCCESS')],
            [$this->entry('A001', 1000, 'FAILED')]
        );
        $arr = $report->toArray();
        $this->assertFalse($arr['balanced']);
        $this->assertSame(1, $arr['matched_count']);
        $this->assertSame(1, $arr['by_type'][Discrepancy::STATUS_MISMATCH]);
    }
}
