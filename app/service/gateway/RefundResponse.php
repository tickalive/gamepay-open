<?php

namespace app\service\gateway;

final class RefundResponse
{
    public const PENDING = 'PENDING';
    public const SUCCESS = 'SUCCESS';
    public const FAILED = 'FAILED';

    public function __construct(
        public readonly string $status,          // PENDING / SUCCESS / FAILED
        public readonly ?string $channelRefundNo = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->status === self::SUCCESS;
    }
}
