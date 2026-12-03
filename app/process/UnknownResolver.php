<?php

namespace app\process;

use Workerman\Timer;

/**
 * UNKNOWN 态收敛进程（原创）
 *
 * 支付回调用：订单进入 UNKNOWN（超时/网络异常）后，禁止自动重试（防双充 #03），
 * 由本进程定时调渠道查单接口收敛到 SUCCESS/FAILED。
 *
 * 设计：
 * - 非监听进程，默认关闭（config/process.php enable=false）
 * - 单进程，每轮批量取 UNKNOWN 单，逐笔主动查单
 * - 每次查单走 GatewayInterface::query()，结果写回走状态机 CAS
 *
 * 注意：不在此持有 DB/渠道连接跨 Timer 周期，每轮独立获取释放。
 */
final class UnknownResolver
{
    private const INTERVAL = 60;

    public function onWorkerStart(): void
    {
        Timer::add(self::INTERVAL, function (): void {
            // 调度钩子：生产实现批量查 UNKNOWN 单 → GatewayFactory::query() →
            // OrderStatus CAS 写回。开源示例层只留骨架，不含真实通道调用。
        });
    }
}
