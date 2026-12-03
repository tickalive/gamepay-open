<?php

namespace app\service\notify;

/**
 * 订单存储接口（依赖倒置，便于测试注入内存实现）
 *
 * 生产实现用 MySQL：
 *   findByOutTradeNo: SELECT * FROM orders WHERE out_trade_no = ?
 *   transition: UPDATE orders SET status=? WHERE out_trade_no=? AND status IN (...)
 *              返回 affected_rows > 0
 */
interface OrderStoreInterface
{
    /**
     * 返回 ['amount_minor'=>int, 'currency'=>string, 'status'=>string]，找不到返回 null
     */
    public function findByOutTradeNo(string $outTradeNo): ?array;

    /**
     * CAS 流转：仅当当前状态在前驱集合中才更新，返回是否命中（影响行数>0）
     *
     * @param string[] $predecessors 允许的前驱状态（来自 OrderStatus::predecessorsFor）
     */
    public function transition(string $outTradeNo, string $targetStatus, array $predecessors): bool;

    /**
     * 退款金额累加（带上限），用于部分退款（#34 金额字段用累加不用赋值）
     */
    public function addRefundedAmount(string $outTradeNo, int $minor): bool;
}
