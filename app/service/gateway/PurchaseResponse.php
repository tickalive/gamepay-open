<?php

namespace app\service\gateway;

/**
 * 发起支付结果
 *
 * redirectUrl / formHtml 二选一：跳转型通道给 URL，表单型通道给自动提交表单。
 * channelTradeNo 可能为空（部分通道下单成功但交易号在回调时才给）。
 */
final class PurchaseResponse
{
    public function __construct(
        public readonly bool $success,
        public readonly ?string $channelTradeNo = null,
        public readonly ?string $redirectUrl = null,
        public readonly ?string $formHtml = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
    ) {}
}
