<?php

namespace app\service\notify;

/**
 * 回调幂等处理器
 *
 * 经验来源（#25 重复通知 / #03 双充 / 发货双态）：
 * - 回调是"至少一次 + 可能乱序"，同一 event 可能到达多次
 * - (gateway_code, event_id) 唯一索引是幂等根基；冲突即视为已处理，直接回 2xx
 * - 我方主动发货也要幂等：NOTIFIED（对方确认收到）≠ DELIVERED（拿到凭证），
 *   两个状态不能合并成一个布尔，否则永远分不清"没发"和"不知道发没发"
 */
final class NotifyIdempotency
{
    private \Closure $redisCall;

    /**
     * @param callable $redisCall 签名：function(string $script, array $keys, array $args): int
     */
    public function __construct(callable $redisCall)
    {
        $this->redisCall = \Closure::fromCallable($redisCall);
    }

    /**
     * SETNX 抢占事件处理权：返回 true 表示首次到达需处理，false 表示重复直接忽略。
     *
     * Lua 保证 SETNX + EXPIRE 原子；key 保留 7 天足以覆盖任何渠道重试周期。
     */
    public function claim(string $gatewayCode, string $eventId, int $ttlSeconds = 604800): bool
    {
        $key = sprintf('gp:notify:%s:%s', $gatewayCode, $eventId);
        $lua = <<<'LUA'
local ok = redis.call('SET', KEYS[1], '1', 'NX', 'EX', tonumber(ARGV[1]))
if ok then return 1 else return 0 end
LUA;
        $r = ($this->redisCall)($lua, [$key], [$ttlSeconds]);
        return (int)$r === 1;
    }

    /**
     * 处理失败时释放占位，允许渠道重试（否则一次瞬时故障就永久丢失回调）
     */
    public function release(string $gatewayCode, string $eventId): void
    {
        $key = sprintf('gp:notify:%s:%s', $gatewayCode, $eventId);
        ($this->redisCall)("return redis.call('DEL', KEYS[1])", [$key], []);
    }
}
