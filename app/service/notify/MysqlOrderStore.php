<?php

namespace app\service\notify;

/**
 * MySQL 订单存储实现（生产用）
 *
 * 表名与字段定义见 docs/PRODUCTION-SETUP.md。
 * 用 PDO 预处理，CAS 靠 affected_rows 判断，杜绝覆盖式更新（#34）。
 */
final class MysqlOrderStore implements OrderStoreInterface
{
    public function __construct(private readonly \PDO $pdo) {}

    public function findByOutTradeNo(string $outTradeNo): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT amount_minor, currency, status, refunded_amount FROM payment_orders WHERE out_trade_no = ? LIMIT 1'
        );
        $stmt->execute([$outTradeNo]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function transition(string $outTradeNo, string $targetStatus, array $predecessors): bool
    {
        if ($predecessors === []) {
            return false; // 无合法前驱，说明目标态不可达
        }
        $ph = implode(',', array_fill(0, count($predecessors), '?'));
        $sql = "UPDATE payment_orders SET status = ? WHERE out_trade_no = ? AND status IN ($ph)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$targetStatus, $outTradeNo], $predecessors));
        return $stmt->rowCount() > 0;
    }

    public function addRefundedAmount(string $outTradeNo, int $minor): bool
    {
        // 累加而非赋值（#34）；生产应加 WHERE refunded_amount + ? <= amount_minor 上限约束
        $stmt = $this->pdo->prepare(
            'UPDATE payment_orders SET refunded_amount = refunded_amount + ? WHERE out_trade_no = ?'
        );
        $stmt->execute([$minor, $outTradeNo]);
        return $stmt->rowCount() > 0;
    }
}
