<?php

namespace app\service\gateway;

/**
 * 回调通知的原始事件对象
 *
 * 设计要点（对应 #25 重复通知）：适配器只负责把报文解析成这个对象，
 * 不判断是否重复、不回 2xx、不写库。幂等与状态流转由 NotifyService 处理。
 */
final class NotifyData
{
    public const EVT_PAY_SUCCESS = 'PAY_SUCCESS';
    public const EVT_REFUND_SUCCESS = 'REFUND_SUCCESS';
    public const EVT_DISPUTE = 'DISPUTE';
    public const EVT_UNKNOWN = 'UNKNOWN';

    public function __construct(
        public readonly string $eventId,         // 通道事件ID，用于幂等（gateway_code+event_id 唯一）
        public readonly string $eventType,       // EVT_* 常量之一
        public readonly ?string $outTradeNo = null,
        public readonly ?string $channelTradeNo = null,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?int $eventTime = null,  // 事件时间戳（秒），用于防重放窗口校验
        public readonly array $raw = [],         // 原始解析数据，便于排查
    ) {}
}
