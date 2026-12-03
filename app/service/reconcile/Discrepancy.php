<?php

namespace app\service\reconcile;

/**
 * 对账差异（值对象）——开源层
 */
final class Discrepancy
{
    public const ONLY_LOCAL    = 'ONLY_LOCAL';     // 本地有、渠道账单无
    public const ONLY_CHANNEL  = 'ONLY_CHANNEL';   // 渠道有、本地无
    public const AMOUNT_MISMATCH = 'AMOUNT_MISMATCH'; // 金额不符
    public const STATUS_MISMATCH = 'STATUS_MISMATCH'; // 状态不符
    public const CURRENCY_MISMATCH = 'CURRENCY_MISMATCH'; // 币种不符

    public function __construct(
        public readonly string $type,
        public readonly string $matchKey,
        public readonly ?LedgerEntry $local,
        public readonly ?LedgerEntry $channel,
        public readonly string $detail,
    ) {}

    public function toArray(): array
    {
        return [
            'type'      => $this->type,
            'key'       => $this->matchKey,
            'local'     => $this->local?->bizNo,
            'channel'   => $this->channel?->bizNo,
            'detail'    => $this->detail,
        ];
    }
}
