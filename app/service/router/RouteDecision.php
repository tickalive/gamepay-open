<?php

namespace app\service\router;

/**
 * 路由决策结果（值对象）——开源层
 */
final class RouteDecision
{
    /** @param array<int,array{gateway:string,score:float,reason:string}> $ranked 全部候选打分排名 */
    public function __construct(
        public readonly ?string $selectedGateway,
        public readonly array $ranked,
        public readonly string $reason,
    ) {}

    public function isRouted(): bool
    {
        return $this->selectedGateway !== null;
    }
}
