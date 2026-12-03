<?php

/**
 * webman 自定义进程配置 —— 支付网关并发策略（原创设计）
 *
 * 对应任务 1.2.6，设计依据见 docs/concurrency-strategy.md
 *
 * 核心决策（依据 walkor 2025-05-29 官方回复）：
 *   webman + illuminate/database 的连接池「只支持自动取还，不支持手动归还」。
 *   因此支付回调这类"要求强一致、事务边界清晰"的场景，采用
 *   「多进程 + 同步 MySQL」而非依赖协程连接池，避免连接泄漏与事务串扰。
 *
 * 这里只定义：
 *   1) 对账异步任务进程（非监听，Timer 驱动）
 *   2) 回调积压重放进程（可选，非监听）
 * HTTP 主进程由 webman 默认管理，不在此重复定义。
 */

use Workerman\Worker;

return [
    // 对账任务进程：定时执行渠道账单拉取 + 比对（见 docs/concurrency-strategy.md）
    'reconcile' => [
        'handler'  => app\process\ReconcileWorker::class,
        'count'    => 1,          // 单进程避免重复对账；分片任务由进程内部按 shard 调度
        'reloadable' => true,
        'enable'   => true,
    ],

    // 回调积压重放进程：处理 UNKNOWN 态的主动查单收敛（可选启用）
    'unknown-resolver' => [
        'handler'  => app\process\UnknownResolver::class,
        'count'    => 1,
        'reloadable' => true,
        'enable'   => false,      // 默认关闭，生产按需开启
    ],
];
