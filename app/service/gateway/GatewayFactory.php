<?php

namespace app\service\gateway;

use app\service\gateway\Adapter\AlipayGateway;
use app\service\gateway\Adapter\PayPalGateway;
use GuzzleHttp\Client;

/**
 * 通道适配器工厂（按 code 构造）
 *
 * 密钥从环境变量读取——客户自带通道与密钥，本系统绝不硬编码/入库（合规边界）。
 * 生产可替换为容器注入。
 */
final class GatewayFactory
{
    public static function make(string $code): ?GatewayInterface
    {
        $http = new Client(['timeout' => 10]);
        $sandbox = getenv('GATEWAY_SANDBOX') !== 'false';

        return match (strtolower($code)) {
            'paypal' => new PayPalGateway(
                clientId: (string)getenv('PAYPAL_CLIENT_ID'),
                secret: (string)getenv('PAYPAL_SECRET'),
                http: $http,
                sandbox: $sandbox,
                webhookId: (string)getenv('PAYPAL_WEBHOOK_ID'),
            ),
            'alipay' => new AlipayGateway(
                appId: (string)getenv('ALIPAY_APP_ID'),
                merchantPrivateKey: (string)getenv('ALIPAY_PRIVATE_KEY'),
                alipayPublicKey: (string)getenv('ALIPAY_PUBLIC_KEY'),
                http: $http,
                sandbox: $sandbox,
            ),
            default => null,
        };
    }
}
