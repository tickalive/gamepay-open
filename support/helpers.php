<?php
/**
 * 全局辅助函数
 *
 * 设计决策：金额相关函数一律走"最小单位整数"，杜绝浮点累加误差。
 * 对应经验：资金计算中 0.1+0.2 的浮点陷阱在游戏多币种结算中会被放大。
 */

if (!function_exists('money_minor')) {
    /**
     * 把"元/主单位"字符串安全转换为最小单位整数（分/仙）
     * 不使用 float 中转，避免精度丢失。
     *
     * @param string $amount 如 "10.05"
     * @param int $scale 小数位数（币种决定，通常 2；日元 0）
     * @return int
     */
    function money_minor(string $amount, int $scale = 2): int
    {
        $amount = trim($amount);
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', $amount, $m)) {
            throw new InvalidArgumentException("非法金额格式: {$amount}");
        }
        $int = $m[1];
        $frac = $m[2] ?? '';
        $frac = str_pad(substr($frac, 0, $scale), $scale, '0');
        return (int)($int . $frac);
    }
}

if (!function_exists('money_major')) {
    /**
     * 最小单位整数格式化回主单位字符串（仅用于展示/日志，不参与计算）
     */
    function money_major(int $minor, int $scale = 2): string
    {
        $neg = $minor < 0;
        $s = (string)abs($minor);
        if ($scale === 0) {
            return ($neg ? '-' : '') . $s;
        }
        $s = str_pad($s, $scale + 1, '0', STR_PAD_LEFT);
        $int = substr($s, 0, -$scale);
        $frac = substr($s, -$scale);
        return ($neg ? '-' : '') . $int . '.' . $frac;
    }
}

if (!function_exists('mask_secret')) {
    /**
     * 日志脱敏：只保留前 4 后 4 位
     */
    function mask_secret(string $value): string
    {
        $len = strlen($value);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($value, 0, 4) . str_repeat('*', $len - 8) . substr($value, -4);
    }
}
