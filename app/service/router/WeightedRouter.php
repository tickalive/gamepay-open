<?php

namespace app\service\router;

/**
 * 加权路由引擎（开源示例层）
 *
 * 设计思想（思想可开源）：按地区/金额过滤 → 按成功率与费率加权打分 → 选最高分。
 * 原创表达（本类）：评分公式、权重默认值、决策结构均为全新设计。
 *
 * 合规红线（§0.5-2）：
 * - 费率与成功率数据由调用方注入，本类不内置任何运营数据。
 * - 配置格式是纯 PHP 值对象数组，非任何既有 channel_rule / channel_rate 表结构。
 *
 * 闭源边界（Phase 2）：动态成功率反馈、时段路由、灰度流量分配、熔断联动
 * 均不在本示例层，见 docs/routing-and-sharding.md。
 */
final class WeightedRouter
{
    /** 默认评分权重：成功率权重高于费率（到账确定性优先于成本） */
    private const DEFAULT_WEIGHTS = [
        'success' => 0.7,
        'fee'     => 0.3,
    ];

    /**
     * @param array<string,float> $globalWeights 覆盖默认权重，键 success/fee
     */
    public function __construct(private readonly array $globalWeights = []) {}

    /**
     * 从候选中选一条最优通道
     *
     * @param array<int,RouteCandidate> $candidates
     */
    public function route(RouteRequest $req, array $candidates): RouteDecision
    {
        // 1) 硬约束过滤：启用 + 地区 + 金额
        $feasible = [];
        foreach ($candidates as $c) {
            if (!$c->enabled) {
                continue;
            }
            if (!$c->supportsRegion($req->region)) {
                continue;
            }
            if (!$c->supportsAmount($req->amountMinor)) {
                continue;
            }
            $feasible[] = $c;
        }

        if ($feasible === []) {
            return new RouteDecision(null, [], 'no_feasible_candidate');
        }

        // 2) 加权打分
        $weights = array_merge(self::DEFAULT_WEIGHTS, $this->globalWeights);
        $ranked = [];
        foreach ($feasible as $c) {
            // 未知成功率按 0.5 中性值处理；未知费率按 0（不惩罚）
            $success = $c->successRate ?? 0.5;
            $fee = $c->feeRate ?? 0.0;
            // 费率是"成本"，取反后转为"越高越好"，再做线性归一到 0~1
            $feeScore = 1.0 - min(1.0, max(0.0, $fee));
            $score = $weights['success'] * $success + $weights['fee'] * $feeScore;

            // 单通道策略权重（调用方按 gatewayCode 微调）
            if (isset($req->weights[$c->gatewayCode])) {
                $score *= max(0.0, (float)$req->weights[$c->gatewayCode]);
            }

            $ranked[] = [
                'gateway' => $c->gatewayCode,
                'score'   => round($score, 6),
                'reason'  => $this->explain($c, $success, $fee),
            ];
        }

        // 3) 降序排名，分数相同按 gatewayCode 字典序保证确定性（可复现）
        usort($ranked, function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp($a['gateway'], $b['gateway']);
            }
            return $a['score'] > $b['score'] ? -1 : 1;
        });

        return new RouteDecision(
            $ranked[0]['gateway'],
            $ranked,
            'weighted_score',
        );
    }

    /** 生成可读的打分理由（便于排查，不暴露真实费率） */
    private function explain(RouteCandidate $c, float $success, float $fee): string
    {
        return sprintf(
            'success=%.3f fee=%.4f region_ok amount_ok',
            $success,
            $fee,
        );
    }
}
