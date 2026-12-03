<?php

namespace app\service\order;

/**
 * 订单状态机
 *
 * 核心经验（来自真实踩坑）：
 * 1. 必须有 UNKNOWN 态——超时不判失败，禁止重试，靠主动查询收敛（防双充）
 * 2. 状态单向推进，更新带前序状态条件（WHERE status IN 允许的前驱）——
 *    这既是乱序保护，也是幂等：影响行数为 0 说明已推进过，直接返回成功
 * 3. 终态不可被任何回调改写，只能人工工单改写
 * 4. 渠道回调是"至少一次 + 可能乱序"，收到顺序 ≠ 业务发生顺序
 */
final class OrderStatus
{
    public const CREATED   = 'CREATED';    // 已创建，未发起支付
    public const PAYING    = 'PAYING';     // 已发起支付，等待结果
    public const UNKNOWN   = 'UNKNOWN';    // 超时/网络异常——不确定，禁止自动重试
    public const SUCCESS   = 'SUCCESS';    // 支付成功（终态之一）
    public const FAILED    = 'FAILED';     // 明确失败（可发起新 attempt）
    public const REFUNDING = 'REFUNDING';  // 退款中
    public const PARTIAL_REFUNDED = 'PARTIAL_REFUNDED'; // 部分退款
    public const REFUNDED  = 'REFUNDED';   // 已全额退款（终态）
    public const DISPUTED  = 'DISPUTED';   // 争议/拒付（终态）

    /**
     * 允许的状态迁移表：当前态 => 可迁移到的目标态集合
     *
     * 单向推进，永不回头。任何不在集合内的迁移都视为"已处理过的重复事件"，
     * 上层据此返回成功（幂等），而不是报错。
     */
    private const TRANSITIONS = [
        self::CREATED   => [self::PAYING, self::FAILED],
        self::PAYING    => [self::SUCCESS, self::FAILED, self::UNKNOWN],
        self::UNKNOWN   => [self::SUCCESS, self::FAILED], // 只能被主动查询收敛
        self::FAILED    => [],                             // 失败是终态，重试走新 attempt
        self::SUCCESS   => [self::REFUNDING, self::PARTIAL_REFUNDED, self::DISPUTED],
        self::REFUNDING => [self::PARTIAL_REFUNDED, self::REFUNDED, self::DISPUTED],
        self::PARTIAL_REFUNDED => [self::REFUNDED, self::DISPUTED],
        self::REFUNDED  => [],  // 终态：不可被任何回调改写
        self::DISPUTED  => [],  // 终态：不可被任何回调改写
    ];

    /** 终态集合：只能人工工单改写，代码层面永不接受迁移 */
    private const TERMINAL = [
        self::FAILED, self::REFUNDED, self::DISPUTED,
    ];

    /**
     * 判断状态迁移是否合法
     */
    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * 取迁移到目标态所允许的所有前驱态（用于构造 CAS 的 WHERE status IN (...)）
     *
     * 用法：UPDATE orders SET status = :to WHERE out_trade_no = :no AND status IN (:predecessors)
     * 影响行数为 0 => 该事件已处理过（乱序/重复），直接返回成功。
     */
    public static function predecessorsFor(string $to): array
    {
        $preds = [];
        foreach (self::TRANSITIONS as $from => $targets) {
            if (in_array($to, $targets, true)) {
                $preds[] = $from;
            }
        }
        return $preds;
    }

    /**
     * 是否终态
     */
    public static function isTerminal(string $status): bool
    {
        return in_array($status, self::TERMINAL, true);
    }

    /**
     * 是否资金已确定到账（发货判断依据——只有 SUCCESS 才能发货，UNKNOWN 绝不能发货）
     */
    public static function isPaid(string $status): bool
    {
        return $status === self::SUCCESS;
    }

    public static function all(): array
    {
        return array_keys(self::TRANSITIONS);
    }
}
