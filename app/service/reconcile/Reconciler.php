<?php

namespace app\service\reconcile;

/**
 * 基础对账器（简化版）——开源层
 *
 * 思想（合法复用）：渠道账单 ↔ 本地订单 逐笔比对，识别差异。
 * 原创表达：差异分类、匹配键构造、结果结构均为全新设计。
 *
 * 三层对账的完整版（渠道账单 ↔ 支付流水 ↔ 业务订单 + 多币种汇兑损益）
 * 属 Phase 2 闭源壁垒，不在本仓库。此处为开源简化版：两层直接比对。
 *
 * 关键约束：
 * - 以业务单号+币种为匹配键，不用渠道交易号（部分渠道下单时无交易号）
 * - 金额按最小单位整数精确比较，不用浮点（#33）
 * - 状态先归一化再比（渠道状态名各异，由调用方传入归一化后的值）
 */
final class Reconciler
{
    /**
     * @param array<int,LedgerEntry> $local   本地订单行
     * @param array<int,LedgerEntry> $channel 渠道账单行
     */
    public function reconcile(array $local, array $channel): ReconcileReport
    {
        $localMap = [];
        foreach ($local as $e) {
            $localMap[$e->matchKey()] = $e;
        }
        $channelMap = [];
        foreach ($channel as $e) {
            $channelMap[$e->matchKey()] = $e;
        }

        $diffs = [];
        $matched = 0;

        // 遍历本地
        foreach ($localMap as $key => $le) {
            if (!isset($channelMap[$key])) {
                $diffs[] = new Discrepancy(
                    Discrepancy::ONLY_LOCAL, $key, $le, null,
                    '本地有此单，渠道账单缺失'
                );
                continue;
            }
            $ce = $channelMap[$key];
            $matched++;
            // 金额精确比较（整数）
            if ($le->amountMinor !== $ce->amountMinor) {
                $diffs[] = new Discrepancy(
                    Discrepancy::AMOUNT_MISMATCH, $key, $le, $ce,
                    sprintf('金额不符：local=%d channel=%d', $le->amountMinor, $ce->amountMinor)
                );
            }
            // 币种（理论上 matchKey 已含币种，此处防御性校验）
            if ($le->currency !== $ce->currency) {
                $diffs[] = new Discrepancy(
                    Discrepancy::CURRENCY_MISMATCH, $key, $le, $ce,
                    sprintf('币种不符：local=%s channel=%s', $le->currency, $ce->currency)
                );
            }
            // 状态（归一化后比较）
            if (strtoupper($le->status) !== strtoupper($ce->status)) {
                $diffs[] = new Discrepancy(
                    Discrepancy::STATUS_MISMATCH, $key, $le, $ce,
                    sprintf('状态不符：local=%s channel=%s', $le->status, $ce->status)
                );
            }
        }

        // 渠道有、本地无
        foreach ($channelMap as $key => $ce) {
            if (!isset($localMap[$key])) {
                $diffs[] = new Discrepancy(
                    Discrepancy::ONLY_CHANNEL, $key, null, $ce,
                    '渠道账单有此单，本地缺失'
                );
            }
        }

        return new ReconcileReport(
            localCount: count($localMap),
            channelCount: count($channelMap),
            matchedCount: $matched,
            discrepancies: $diffs,
        );
    }
}
