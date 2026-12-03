<?php

namespace app\service\order;

/**
 * 分段式业务订单号生成器
 *
 * 结构：YYYYMMDD + 业务线(2位) + 分片(1位) + 当日序列(6位)
 *  例：20261128 04 3 000123  => 20261128043000123 (17位，<=20)
 *
 * 对应经验（#21 跨天序列 + #04 大整数精度 + 分段式结构）：
 * - "取日期 + INCR + 设过期" 必须压进一个 Lua 脚本原子执行，否则跨天会错位/重复
 * - 单号是字符串，全程不用 int 承载（避免 JS 2^53 精度丢失）
 * - 序列 key 按 (日期, 业务线) 分，分片号避免分库独立计数撞车
 */
final class TradeNoGenerator
{
    /** Lua：INCR 后再设过期，返回当前序列。首次调用自动从 1 开始。 */
    public const LUA_INCR_AND_EXPIRE = <<<'LUA'
local v = redis.call('INCR', KEYS[1])
if v == 1 then
  redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
end
return v
LUA;

    private int $shardId;        // 分片号 0-9，避免分库独立计数撞车
    private \Closure $redisCall; // 执行 eval 的回调，便于测试注入
    private string $timezone;

    /**
     * @param callable $redisCall 签名：function(string $script, array $keys, array $args): int
     */
    public function __construct(
        int $shardId,
        callable $redisCall,
        string $timezone = 'Asia/Shanghai',
        private readonly int $seqWidth = 6,
        private readonly int $keyTtlSeconds = 172800, // 48h，跨天后留缓冲
    ) {
        if ($shardId < 0 || $shardId > 9) {
            throw new \InvalidArgumentException('分片号必须是 0-9');
        }
        $this->shardId = $shardId;
        $this->redisCall = \Closure::fromCallable($redisCall);
        $this->timezone = $timezone;
    }

    /**
     * 生成下一个业务订单号
     *
     * @param string $businessLine 2位数字业务线标识，如 '04'
     */
    public function next(string $businessLine = '01'): string
    {
        if (!preg_match('/^\d{2}$/', $businessLine)) {
            throw new \InvalidArgumentException('业务线必须是2位数字');
        }

        $date = (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone)))->format('Ymd');
        $key = sprintf('gp:seq:%s:%s', $date, $businessLine);

        $seq = ($this->redisCall)(self::LUA_INCR_AND_EXPIRE, [$key], [$this->keyTtlSeconds]);
        $seq = (int)$seq;

        $max = (int)str_repeat('9', $this->seqWidth);
        if ($seq > $max) {
            throw new \RuntimeException('当日序列溢出，请检查分片或扩大位数');
        }

        return $date . $businessLine . $this->shardId . str_pad((string)$seq, $this->seqWidth, '0', STR_PAD_LEFT);
    }

    /**
     * 供测试/校验：解析单号各段
     */
    public static function parse(string $no): ?array
    {
        if (!preg_match('/^(\d{8})(\d{2})(\d)(\d{6})$/', $no, $m)) {
            return null;
        }
        return [
            'date' => $m[1],
            'business_line' => $m[2],
            'shard' => (int)$m[3],
            'sequence' => (int)$m[4],
        ];
    }
}
