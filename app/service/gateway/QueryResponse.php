<?php

namespace app\service\gateway;

/**
 * 渠道查单结果
 *
 * status 使用渠道原始状态字符串，由上层映射到本系统状态机——
 * 适配器不直接写本系统状态码，保持协议翻译与业务判断分离。
 */
final class QueryResponse
{
    public const FOUND = 'FOUND';
    public const NOT_FOUND = 'NOT_FOUND';

    public function __construct(
        public readonly string $result,          // FOUND / NOT_FOUND
        public readonly ?string $rawStatus = null,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?string $paidAt = null,  // 渠道支付时间（UTC ISO8601）
        public readonly ?string $errorMessage = null,
    ) {}

    public function found(): bool
    {
        return $this->result === self::FOUND;
    }
}
