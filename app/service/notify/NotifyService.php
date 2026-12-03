<?php

namespace app\service\notify;

use app\service\gateway\GatewayInterface;
use app\service\gateway\NotifyData;
use app\service\order\OrderStatus;

/**
 * 回调编排服务（整个支付回调的中枢）
 *
 * 严格实现架构文档 2.6 的 7 项校验，顺序不可颠倒：
 *  1. 验签（适配器，字节层原文）→ 失败 403，不重试
 *  2. 解析事件（适配器）
 *  3. 幂等抢占（gateway_code + event_id）→ 重复直接 200
 *  4. 金额/币种/订单号/时间窗校验 → 失败 403
 *  5. 状态流转（CAS，防乱序）
 *  6. 回 2xx
 *
 * 关键原则（#31）：验签失败不重试，验签通过但业务失败才进重试/人工队列。
 * 关键原则（#25）：任何"已处理"情形都回 2xx，绝不让渠道误以为失败而无限重发。
 */
final class NotifyService
{
    public function __construct(
        private readonly NotifyIdempotency $idempotency,
        private readonly SignatureVerifier $verifier,
        private readonly OrderStoreInterface $orderStore,
        private readonly int $timeTolerance = 300,
    ) {}

    public function handle(
        GatewayInterface $gateway,
        string $rawBody,
        array $headers
    ): NotifyResult {
        // 1. 验签（失败 403，且不进幂等/业务，避免伪造请求消耗资源）
        if (!$gateway->verifyNotifyRaw($rawBody, $headers)) {
            return new NotifyResult(NotifyResult::REJECTED, 'SIGN_INVALID');
        }

        // 2. 解析事件
        try {
            $event = $gateway->parseNotify($rawBody, $headers);
        } catch (\Throwable $e) {
            return new NotifyResult(NotifyResult::REJECTED, 'PARSE_FAILED');
        }

        if ($event->eventId === '') {
            return new NotifyResult(NotifyResult::REJECTED, 'EVENT_ID_MISSING');
        }

        // 3. 幂等抢占：重复回调直接 200（不再走业务）
        if (!$this->idempotency->claim($gateway->code(), $event->eventId)) {
            return new NotifyResult(NotifyResult::OK, 'DUPLICATE_IGNORED');
        }

        try {
            // 4. 业务校验：订单存在 + 金额/币种一致 + 时间窗
            $result = $this->checkBusiness($event);
            if ($result !== null) {
                $this->idempotency->release($gateway->code(), $event->eventId);
                return $result;
            }

            // 5. 状态流转（CAS 防乱序）
            $this->applyState($event);

            return new NotifyResult(NotifyResult::OK, 'PROCESSED');
        } catch (\Throwable $e) {
            // 系统错误：释放幂等占位，返回 500 让渠道重试（#31 业务失败进重试）
            $this->idempotency->release($gateway->code(), $event->eventId);
            return new NotifyResult(NotifyResult::ERROR, 'INTERNAL_ERROR');
        }
    }

    /**
     * 业务一致性校验（架构 2.6 第 2-7 项）
     */
    private function checkBusiness(NotifyData $event): ?NotifyResult
    {
        if ($event->outTradeNo === null || $event->outTradeNo === '') {
            return new NotifyResult(NotifyResult::REJECTED, 'ORDER_NO_MISSING');
        }
        $order = $this->orderStore->findByOutTradeNo($event->outTradeNo);
        if ($order === null) {
            return new NotifyResult(NotifyResult::REJECTED, 'ORDER_NOT_FOUND');
        }

        // 2. 金额一致（只有支付成功事件需要比对金额；退款类可能只退部分）
        if ($event->eventType === NotifyData::EVT_PAY_SUCCESS) {
            $errors = $this->verifier->checkBusiness(
                callbackAmountMinor: $event->amountMinor ?? -1,
                orderAmountMinor: (int)$order['amount_minor'],
                callbackCurrency: $event->currency ?? '',
                orderCurrency: (string)$order['currency'],
                eventTime: $event->eventTime,
                tolerance: $this->timeTolerance,
            );
            if ($errors !== []) {
                return new NotifyResult(NotifyResult::REJECTED, implode(',', $errors));
            }
        }

        return null;
    }

    /**
     * 按事件类型做状态流转（CAS，前序状态由状态机给出）
     */
    private function applyState(NotifyData $event): void
    {
        $target = match ($event->eventType) {
            NotifyData::EVT_PAY_SUCCESS => OrderStatus::SUCCESS,
            NotifyData::EVT_REFUND_SUCCESS => OrderStatus::REFUNDED,
            NotifyData::EVT_DISPUTE => OrderStatus::DISPUTED,
            default => null, // UNKNOWN 类事件不流转状态
        };
        if ($target === null) {
            return;
        }
        $preds = OrderStatus::predecessorsFor($target);
        // 影响行数为 0 说明已经推进过（乱序/重复），直接视为成功幂等收口
        $this->orderStore->transition($event->outTradeNo, $target, $preds);

        // 退款事件：累加退款金额（#34 累加+上限，不在本次演示的 CAS 内强求事务）
        if ($event->eventType === NotifyData::EVT_REFUND_SUCCESS && $event->amountMinor !== null) {
            $this->orderStore->addRefundedAmount($event->outTradeNo, $event->amountMinor);
        }
    }
}
