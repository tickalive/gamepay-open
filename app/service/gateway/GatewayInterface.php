<?php

namespace app\service\gateway;

/**
 * 支付通道适配器统一接口
 *
 * 设计决策（对应架构文档 2.1）：
 * - 适配器只做"协议翻译"，不做业务判断。业务判断（金额核对、状态流转、幂等）
 *   一律交给上层 service，适配器不得擅自决定订单状态。
 * - parseNotify 返回 NotifyData 原始事件对象，由上层决定是否回 2xx，
 *   适配器不在这里 echo 'success' 或返回错误码（避免重复通知被误判）。
 */
interface GatewayInterface
{
    /**
     * 通道唯一标识（如 paypal / alipay），用于幂等键与流水归属
     */
    public function code(): string;

    /**
     * 发起支付
     */
    public function purchase(PurchaseRequest $req): PurchaseResponse;

    /**
     * 查询渠道订单状态
     */
    public function query(string $channelTradeNo): QueryResponse;

    /**
     * 退款
     */
    public function refund(RefundRequest $req): RefundResponse;

    /**
     * 解析回调通知为原始事件对象
     *
     * $rawBody 必须是 php://input 的字节层原文，禁止先 json_decode 再拼装，
     * 否则签名校验会因重序列化而失败。
     */
    public function parseNotify(string $rawBody, array $headers): NotifyData;

    /**
     * 校验回调消息是否确实来自渠道（协议相关：PayPal 调验证 API / 支付宝 RSA2 本地验签）
     *
     * 这是"协议翻译"的一部分，故归适配器；而金额核对、状态流转、幂等是"业务判断"，归上层 service。
     * $rawBody 必须是字节层原文（#17）。
     */
    public function verifyNotifyRaw(string $rawBody, array $headers): bool;
}
