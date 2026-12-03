<?php

namespace app\process;

use Workerman\Timer;

/**
 * 对账异步任务进程（原创）
 *
 * 设计：
 * - 非监听进程，Timer 驱动，定时触发对账任务入队
 * - 单进程调度，避免多进程重复拉取同一渠道账单
 * - 真正的比对逻辑在 Reconciler（同步、纯内存，不占 DB 长连接）
 *
 * 注意（webman 连接池约束）：本进程只做"调度 + 入队"，
 * 不在此持有 DB 连接跨 Timer 周期——每次任务独立获取/释放，规避连接泄漏。
 */
final class ReconcileWorker
{
    /** 对账间隔（秒），生产由环境变量覆盖 */
    private const INTERVAL = 300;

    public function onWorkerStart(): void
    {
        Timer::add(self::INTERVAL, function (): void {
            // 调度钩子：生产实现从队列取出待对账任务，调用 Reconciler。
            // 开源示例层只留调度骨架，不含具体渠道账单拉取（属客户侧实现）。
            // 留空是刻意的：避免在此持有跨周期连接。
        });
    }
}
