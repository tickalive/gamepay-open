<?php

namespace app\service\reconcile;

/**
 * 对账报告（值对象）——开源层
 */
final class ReconcileReport
{
    /** @param array<int,Discrepancy> $discrepancies */
    public function __construct(
        public readonly int $localCount,
        public readonly int $channelCount,
        public readonly int $matchedCount,
        public readonly array $discrepancies,
    ) {}

    public function isBalanced(): bool
    {
        return $this->discrepancies === [];
    }

    /** @return array<string,int> 按差异类型统计 */
    public function countByType(): array
    {
        $out = [];
        foreach ($this->discrepancies as $d) {
            $out[$d->type] = ($out[$d->type] ?? 0) + 1;
        }
        return $out;
    }

    /** 导出为可打印的数组（供 CLI / 报告使用） */
    public function toArray(): array
    {
        return [
            'local_count'   => $this->localCount,
            'channel_count' => $this->channelCount,
            'matched_count' => $this->matchedCount,
            'balanced'      => $this->isBalanced(),
            'by_type'       => $this->countByType(),
            'discrepancies' => array_map(fn(Discrepancy $d) => $d->toArray(), $this->discrepancies),
        ];
    }
}
