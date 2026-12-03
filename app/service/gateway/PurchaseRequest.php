<?php

namespace app\service\gateway;

/**
 * 发起支付请求（值对象）
 *
 * 关键点：idempotencyKey 由业务订单号生成，绝不用浏览器传来的 request_id——
 * 浏览器 request_id 可被伪造/重放，无法保证幂等。
 */
final class PurchaseRequest
{
    public function __construct(
        public readonly string $outTradeNo,     // 业务订单号（对外/传渠道/对账）
        public readonly int $amountMinor,       // 金额，最小单位整数
        public readonly string $currency,       // ISO 4217，如 USD / CNY
        public readonly string $subject,        // 商品/订单标题
        public readonly string $returnUrl,      // 同步跳转地址
        public readonly string $notifyUrl,      // 异步回调地址
        public readonly ?string $idempotencyKey = null, // 幂等键，默认取 outTradeNo
        public readonly array $extra = [],      // 通道特有参数（如玩家ID、区服）
    ) {}

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey ?? $this->outTradeNo;
    }
}
