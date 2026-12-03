<?php

namespace app\service\router;

/**
 * 路由候选通道（值对象）——开源层
 *
 * 合规：本类是原创设计，字段命名与结构均为全新定义，
 * 规则配置项由调用方注入，格式与具体系统解耦。
 *
 * 一个候选 = 一条通道在某笔订单上的适配度输入。
 * 费率/成功率由外部注入（客户自己的运营数据），本类只承载，不含任何真实费率数字。
 */
final class RouteCandidate
{
    public function __construct(
        public readonly string $gatewayCode,     // 通道标识，对应 GatewayFactory::make()
        public readonly array $supportedRegions, // 支持的地区码列表（ISO 3166-1 alpha-2）
        public readonly int $minAmountMinor,     // 支持的最小金额（最小单位整数），0 表示不限
        public readonly int $maxAmountMinor,     // 支持的最大金额，0 表示不限
        public readonly ?float $successRate,     // 近窗成功率 0.0~1.0，null 表示未知
        public readonly ?float $feeRate,         // 费率 0.0~1.0，null 表示未知（越低越好）
        public readonly bool $enabled = true,    // 是否启用
    ) {}

    /** 是否支持指定地区 */
    public function supportsRegion(string $region): bool
    {
        return in_array(strtoupper($region), $this->supportedRegions, true);
    }

    /** 金额是否落在支持区间内 */
    public function supportsAmount(int $amountMinor): bool
    {
        if ($amountMinor <= 0) {
            return false;
        }
        if ($this->minAmountMinor > 0 && $amountMinor < $this->minAmountMinor) {
            return false;
        }
        if ($this->maxAmountMinor > 0 && $amountMinor > $this->maxAmountMinor) {
            return false;
        }
        return true;
    }
}
