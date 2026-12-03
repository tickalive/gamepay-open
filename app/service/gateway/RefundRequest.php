<?php

namespace app\service\gateway;

/**
 * 退款请求
 *
 * refundNo 必须在业务侧全局唯一且稳定——重放同一 refundNo 时，
 * 合规通道应返回原退款结果而非发起第二笔退款（幂等由我方生成键，不依赖通道）。
 */
final class RefundRequest
{
    public function __construct(
        public readonly string $refundNo,
        public readonly string $channelTradeNo,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $reason = '',
        public readonly array $extra = [],
    ) {}
}
