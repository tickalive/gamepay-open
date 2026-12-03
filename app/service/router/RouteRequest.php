<?php

namespace app\service\router;

/**
 * 路由请求（值对象）——开源层
 */
final class RouteRequest
{
    public function __construct(
        public readonly string $region,          // 买家地区码（ISO 3166-1 alpha-2）
        public readonly int $amountMinor,        // 金额（最小单位整数）
        public readonly string $currency,        // ISO 4217
        /** @var array<string,float> 通道策略权重，键为 gatewayCode；缺省用默认值 */
        public readonly array $weights = [],
    ) {}
}
