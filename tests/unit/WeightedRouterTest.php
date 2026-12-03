<?php

namespace Tests\unit;

use app\service\router\RouteCandidate;
use app\service\router\RouteRequest;
use app\service\router\WeightedRouter;
use PHPUnit\Framework\TestCase;

/**
 * 路由引擎回归测试
 * 验证：硬约束过滤 / 加权打分 / 确定性排序 / 无候选降级
 */
final class WeightedRouterTest extends TestCase
{
    private function candidate(
        string $code,
        array $regions,
        ?float $success,
        ?float $fee,
        int $min = 0,
        int $max = 0,
        bool $enabled = true
    ): RouteCandidate {
        return new RouteCandidate($code, $regions, $min, $max, $success, $fee, $enabled);
    }

    public function testFiltersByRegionAndAmount(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('US', 1000, 'USD');
        $list = [
            $this->candidate('paypal', ['US'], 0.9, 0.04),
            $this->candidate('alipay', ['CN'], 0.99, 0.01),   // 地区不符
            $this->candidate('stripe', ['US'], 0.8, 0.03, 0, 500), // 金额超限
        ];
        $decision = $router->route($req, $list);
        $this->assertSame('paypal', $decision->selectedGateway);
        $this->assertCount(1, $decision->ranked);
    }

    public function testHigherSuccessWinsWhenWeightsDefault(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('US', 1000, 'USD');
        $list = [
            $this->candidate('low', ['US'], 0.6, 0.01),   // 费率低但成功率低
            $this->candidate('high', ['US'], 0.95, 0.05), // 费率高但成功率高
        ];
        $decision = $router->route($req, $list);
        // 默认 success 权重 0.7 更高，high 应胜出
        $this->assertSame('high', $decision->selectedGateway);
    }

    public function testFeeWeightCanFlipDecision(): void
    {
        // 把费率权重拉满，应选中费率更低的通道
        $router = new WeightedRouter(['success' => 0.1, 'fee' => 0.9]);
        $req = new RouteRequest('US', 1000, 'USD');
        $list = [
            $this->candidate('cheap', ['US'], 0.7, 0.01),
            $this->candidate('expensive', ['US'], 0.99, 0.09),
        ];
        $decision = $router->route($req, $list);
        $this->assertSame('cheap', $decision->selectedGateway);
    }

    public function testUnknownSuccessRateIsNeutral(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('US', 1000, 'USD');
        $list = [
            $this->candidate('unknown', ['US'], null, 0.02), // 成功率未知 → 0.5
            $this->candidate('low', ['US'], 0.3, 0.02),
        ];
        $decision = $router->route($req, $list);
        $this->assertSame('unknown', $decision->selectedGateway);
    }

    public function testDisabledCandidateExcluded(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('US', 1000, 'USD');
        $list = [
            $this->candidate('off', ['US'], 0.99, 0.0, 0, 0, false),
            $this->candidate('on', ['US'], 0.5, 0.05),
        ];
        $decision = $router->route($req, $list);
        $this->assertSame('on', $decision->selectedGateway);
        $this->assertCount(1, $decision->ranked);
    }

    public function testNoFeasibleCandidateDegrades(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('XX', 1000, 'USD');
        $list = [$this->candidate('paypal', ['US'], 0.9, 0.04)];
        $decision = $router->route($req, $list);
        $this->assertFalse($decision->isRouted());
        $this->assertNull($decision->selectedGateway);
        $this->assertSame('no_feasible_candidate', $decision->reason);
    }

    public function testTieBreakIsDeterministic(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('US', 1000, 'USD');
        $list = [
            $this->candidate('zeta', ['US'], 0.8, 0.05),
            $this->candidate('alpha', ['US'], 0.8, 0.05),
        ];
        $d1 = $router->route($req, $list);
        $d2 = $router->route($req, array_reverse($list));
        // 相同分数按字典序，输入顺序不影响结果
        $this->assertSame($d1->selectedGateway, $d2->selectedGateway);
        $this->assertSame('alpha', $d1->selectedGateway);
    }

    public function testSingleChannelWeightCanDemote(): void
    {
        $router = new WeightedRouter();
        $req = new RouteRequest('US', 1000, 'USD', ['best' => 0.1]); // 手动降权
        $list = [
            $this->candidate('best', ['US'], 0.99, 0.0),
            $this->candidate('other', ['US'], 0.6, 0.05),
        ];
        $decision = $router->route($req, $list);
        $this->assertSame('other', $decision->selectedGateway);
    }
}
