<?php

namespace app\controller;

use app\service\gateway\GatewayFactory;
use app\service\notify\NotifyIdempotency;
use app\service\notify\NotifyResult;
use app\service\notify\NotifyService;
use app\service\notify\OrderStoreInterface;
use app\service\notify\SignatureVerifier;
use support\annotation\route\Post;
use support\Request;

/**
 * 支付回调入口控制器
 *
 * 路由：POST /notify/{gateway}（如 /notify/paypal、/notify/alipay）
 *
 * 职责极薄：取原始 body → 调 NotifyService → 按结果映射 HTTP 状态码。
 * 所有业务判断在 NotifyService，控制器不含任何业务逻辑。
 */
class NotifyController
{
    private NotifyService $service;

    public function __construct()
    {
        // 订单存储由容器绑定（见 docs/PRODUCTION-SETUP.md）：
        //   app()->get(OrderStoreInterface::class) → MysqlOrderStore 实例
        // 未绑定时给出明确错误，避免空指针静默失败。
        if (!app()->has(OrderStoreInterface::class)) {
            throw new \RuntimeException(
                'OrderStoreInterface 未在容器中绑定，请参考 docs/PRODUCTION-SETUP.md 配置'
            );
        }

        // Redis 幂等：生产用 support\redis 执行 Lua eval（SETNX + EXPIRE 原子）
        $redisCall = function (string $script, array $keys, array $args) {
            return (int)\support\Redis::eval($script, $keys, $args);
        };

        $this->service = new NotifyService(
            new NotifyIdempotency($redisCall),
            new SignatureVerifier(),
            app()->get(OrderStoreInterface::class),
        );
    }

    #[Post('/notify/{gateway}')]
    public function notify(Request $request, string $gateway)
    {
        $gatewayObj = GatewayFactory::make($gateway);
        if ($gatewayObj === null) {
            return json(['result' => 'UNKNOWN_GATEWAY'], 404);
        }

        // 关键：rawBody() 返回字节层原文，验签全程用它，禁止重序列化（#17）
        $raw = $request->rawBody();
        $result = $this->service->handle($gatewayObj, $raw, $request->header());

        return match ($result->code) {
            NotifyResult::OK => response('success'),              // 2xx：已处理/重复，渠道停止重发
            NotifyResult::REJECTED => json(['error' => $result->message], 403),
            NotifyResult::ERROR => json(['error' => $result->message], 500),
            default => response('success'),
        };
    }
}
