<?php

namespace app\service\gateway;

use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 通道适配器公共基类
 *
 * 收敛三件事：HTTP 客户端、沙箱/生产地址切换、金额单位换算。
 * 子类只实现各通道的协议细节（签名、字段映射、状态映射）。
 *
 * 通道凭据由调用方提供，本类不存储任何商户密钥。
 */
abstract class AbstractGateway implements GatewayInterface
{
    protected ClientInterface $http;
    protected bool $sandbox;

    public function __construct(ClientInterface $http, bool $sandbox = true)
    {
        $this->http = $http;
        $this->sandbox = $sandbox;
    }

    /**
     * 把最小单位整数换算成通道要求的主单位字符串（如 64800 分 => "648.00"）
     * 仅用于传参，不参与运算，杜绝 #33 浮点误差
     */
    protected function toMajor(int $minor, int $scale = 2): string
    {
        return money_major($minor, $scale);
    }

    /**
     * 统一解析 JSON 响应，失败抛异常（不让静默失败扩散）
     */
    protected function json(ResponseInterface $resp): array
    {
        $body = (string)$resp->getBody();
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \RuntimeException('渠道响应非合法 JSON: ' . substr($body, 0, 120));
        }
        return $data;
    }

    /**
     * 取原始 body 字节——验签必须用它，禁止重序列化（#17）
     */
    protected function rawOrThrow(string $rawBody): string
    {
        if ($rawBody === '') {
            throw new \InvalidArgumentException('回调 body 为空');
        }
        return $rawBody;
    }
}
