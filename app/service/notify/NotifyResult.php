<?php

namespace app\service\notify;

/**
 * 回调处理结果（供 Controller 决定 HTTP 状态码）
 */
final class NotifyResult
{
    public const OK = 'OK';             // 已处理 / 重复，回 2xx
    public const REJECTED = 'REJECTED'; // 验签或业务校验失败，回 403
    public const ERROR = 'ERROR';       // 系统错误，回 500（让渠道重试）

    public function __construct(
        public readonly string $code,
        public readonly string $message = '',
    ) {}

    public function isOk(): bool
    {
        return $this->code === self::OK;
    }
}
