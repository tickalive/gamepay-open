<?php

namespace app\service\notify;

/**
 * 回调验签器
 *
 * 铁律（来自 #17 / #31）：
 * - 验签只对 php://input 的原始字节串，绝不 json_decode 后重序列化
 * - 验签与业务消费必须用同一个 $raw，中间不得任何转换
 * - 上了 HTTPS 也必须验签：TLS 管传输，签名管身份，两者不可互相替代
 * - 验签覆盖全部业务字段；验签通过仍要比对金额/币种（签名只证明来源，不证明业务正确）
 */
final class SignatureVerifier
{
    /**
     * HMAC-SHA256 验签（最常用；RSA 通道可注入不同算法）
     *
     * @param string $raw       php://input 原始字节
     * @param string $signature 通道传来的签名
     * @param string $secret    该客户的商户密钥（客户自带，合规边界）
     * @param string $algo      hash_hmac 算法
     */
    public function verify(
        string $raw,
        string $signature,
        string $secret,
        string $algo = 'sha256'
    ): bool {
        if ($raw === '' || $signature === '' || $secret === '') {
            return false;
        }
        $expected = hash_hmac($algo, $raw, $secret);
        return hash_equals($expected, strtolower($signature));
    }

    /**
     * 时间戳防重放：事件时间在允许窗口内才接受
     *
     * @param int $eventTime 事件时间戳（秒）
     * @param int $tolerance 允许偏差秒数（如 300 = ±5分钟）
     */
    public function withinWindow(int $eventTime, int $tolerance = 300): bool
    {
        $now = time();
        return abs($now - $eventTime) <= $tolerance;
    }

    /**
     * 回调 7 项校验中的业务一致性部分（签名有效性由 verify() 负责）
     *
     * @return string[] 失败原因列表，空数组表示全部通过
     */
    public function checkBusiness(
        int $callbackAmountMinor,
        int $orderAmountMinor,
        string $callbackCurrency,
        string $orderCurrency,
        ?int $eventTime = null,
        int $tolerance = 300
    ): array {
        $errors = [];
        // 2. 金额一致
        if ($callbackAmountMinor !== $orderAmountMinor) {
            $errors[] = 'AMOUNT_MISMATCH';
        }
        // 3. 货币一致（统一大写比较）
        if (strtoupper($callbackCurrency) !== strtoupper($orderCurrency)) {
            $errors[] = 'CURRENCY_MISMATCH';
        }
        // 7. 时间戳在窗口内（防重放）
        if ($eventTime !== null && !$this->withinWindow($eventTime, $tolerance)) {
            $errors[] = 'EVENT_EXPIRED';
        }
        return $errors;
    }
}
