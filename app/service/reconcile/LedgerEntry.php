<?php

namespace app\service\reconcile;

/**
 * 对账条目（渠道账单行 或 本地订单行 的统一形态）——开源层
 *
 * 合规：原创设计。时间一律 UTC 秒 + 显式 biz_date（#32 时区指纹坑）。
 * 金额一律最小单位整数（#33 浮点坑）。
 */
final class LedgerEntry
{
    public function __construct(
        public readonly string $bizNo,          // 业务单号（对账匹配的键）
        public readonly int $amountMinor,       // 金额，最小单位整数
        public readonly string $currency,       // ISO 4217
        public readonly string $status,         // 规范化状态：SUCCESS/FAILED/REFUNDED
        public readonly int $createdUtc,        // UTC 秒
        public readonly ?string $bizDate = null, // 业务日期 Y-m-d（按渠道时区算好）
    ) {}

    /** 对账匹配键：业务单号 + 币种（同单号不同币种视为不同记录） */
    public function matchKey(): string
    {
        return $this->bizNo . '|' . $this->currency;
    }
}
