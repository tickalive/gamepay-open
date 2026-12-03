<?php

namespace app\service\gateway\Adapter;

use app\service\gateway\AbstractGateway;
use app\service\gateway\NotifyData;
use app\service\gateway\PurchaseRequest;
use app\service\gateway\PurchaseResponse;
use app\service\gateway\QueryResponse;
use app\service\gateway\RefundRequest;
use app\service\gateway\RefundResponse;
use GuzzleHttp\ClientInterface;

/**
 * 支付宝通道适配器（沙箱 / 生产可切换）
 *
 * 只做协议翻译：RSA2 签名、OpenAPI 下单/查单/退款、回调验签与事件解析。
 * 密钥来源：客户自带 appId / 应用私钥 / 支付宝公钥（合规边界）。
 *
 * 验签要点（#17 / #31）：
 * - 支付宝回调的签名是"剔除 sign/sign_type 后按 key 排序拼接"得到的串，
 *   必须用回调原始参数重建，不能信任任何框架重排后的数组。
 * - 验签通过仍要比对金额/币种/订单号（上层 NotifyService 负责）。
 */
final class AlipayGateway extends AbstractGateway
{
    private const SANDBOX_GATEWAY = 'https://openapi.alipaydev.com/gateway.do';
    private const LIVE_GATEWAY = 'https://openapi.alipay.com/gateway.do';

    public function __construct(
        private readonly string $appId,
        private readonly string $merchantPrivateKey, // 客户自带应用私钥（PKCS8）
        private readonly string $alipayPublicKey,    // 客户自带支付宝公钥
        ClientInterface $http,
        bool $sandbox = true,
    ) {
        parent::__construct($http, $sandbox);
    }

    public function code(): string
    {
        return 'alipay';
    }

    private function gatewayUrl(): string
    {
        return $this->sandbox ? self::SANDBOX_GATEWAY : self::LIVE_GATEWAY;
    }

    /**
     * RSA2 签名：待签串按 key 字典序拼接，openssl SHA256withRSA
     */
    private function sign(array $params): string
    {
        $str = $this->buildSignString($params);
        $key = openssl_pkey_get_private($this->merchantPrivateKey);
        if ($key === false) {
            throw new \RuntimeException('应用私钥格式非法');
        }
        openssl_sign($str, $sign, $key, OPENSSL_ALGO_SHA256);
        return base64_encode($sign);
    }

    /** 构造待签串：排除 sign/sign_type，按 key 排序，空值不参与 */
    private function buildSignString(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $parts[] = $k . '=' . (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v);
        }
        return implode('&', $parts);
    }

    /** 通用 OpenAPI 调用（下单/查单/退款共用） */
    private function call(string $method, array $bizContent): array
    {
        $params = [
            'app_id' => $this->appId,
            'method' => $method,
            'format' => 'JSON',
            'charset' => 'utf-8',
            'sign_type' => 'RSA2',
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode($bizContent, JSON_UNESCAPED_UNICODE),
        ];
        $params['sign'] = $this->sign($params);
        $resp = $this->http->request('POST', $this->gatewayUrl(), [
            'form_params' => $params,
            'headers' => ['Accept' => 'application/json'],
        ]);
        $data = $this->json($resp);
        $key = str_replace('.', '_', $method) . '_response';
        return $data[$key] ?? $data;
    }

    public function purchase(PurchaseRequest $req): PurchaseResponse
    {
        // wap 支付适合游戏移动场景，返回二维码/跳转地址
        $result = $this->call('alipay.trade.wap.pay', [
            'out_trade_no' => $req->outTradeNo,
            'total_amount' => $this->toMajor($req->amountMinor, 2),
            'subject' => $req->subject,
            'product_code' => 'QUICK_WAP_WAY',
            'return_url' => $req->returnUrl,
            'notify_url' => $req->notifyUrl,
        ]);
        $ok = ($result['code'] ?? '') === '10000';
        return new PurchaseResponse(
            success: $ok,
            channelTradeNo: $result['trade_no'] ?? null,
            redirectUrl: $result['qr_code'] ?? null,
            errorCode: $ok ? null : ($result['code'] ?? 'CREATE_FAILED'),
            errorMessage: $ok ? null : ($result['sub_msg'] ?? $result['msg'] ?? null),
        );
    }

    public function query(string $channelTradeNo): QueryResponse
    {
        $result = $this->call('alipay.trade.query', ['trade_no' => $channelTradeNo]);
        if (($result['code'] ?? '') !== '10000') {
            return new QueryResponse(QueryResponse::NOT_FOUND, errorCode: $result['code'] ?? 'NOT_FOUND');
        }
        $amountMinor = isset($result['total_amount'])
            ? (int)round(((float)$result['total_amount']) * 100) : null;
        return new QueryResponse(
            result: QueryResponse::FOUND,
            rawStatus: $result['trade_status'] ?? null,
            amountMinor: $amountMinor,
            currency: 'CNY', // 支付宝以人民币为主，多币种走国际版另一套接口
        );
    }

    public function refund(RefundRequest $req): RefundResponse
    {
        $result = $this->call('alipay.trade.refund', [
            'trade_no' => $req->channelTradeNo,
            'out_request_no' => $req->refundNo, // 退款请求号唯一，天然幂等
            'refund_amount' => $this->toMajor($req->amountMinor, 2),
            'refund_reason' => $req->reason ?: '退款',
        ]);
        $ok = ($result['code'] ?? '') === '10000';
        return new RefundResponse(
            status: $ok ? RefundResponse::SUCCESS : RefundResponse::FAILED,
            channelRefundNo: $result['trade_no'] ?? null,
            errorCode: $ok ? null : ($result['code'] ?? null),
        );
    }

    /**
     * 支付宝回调验签：用回调原始参数重建待签串，RSA2 验签（支付宝公钥）
     *
     * 注意：这里接收的是已解析的关联数组（支付宝是 form 回调，非 JSON body），
     * 但 sign 字段必须是回调原文携带的，不得重算（#17：验签对象不能被重构污染）。
     */
    public function verifyNotifyRaw(string $rawBody, array $headers): bool
    {
        $params = $this->parseFormRaw($rawBody);
        $sign = $params['sign'] ?? '';
        if ($sign === '') {
            return false;
        }
        $str = $this->buildSignString($params);
        $key = openssl_pkey_get_public($this->alipayPublicKey);
        if ($key === false) {
            return false;
        }
        return openssl_verify($str, base64_decode($sign), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public function parseNotify(string $rawBody, array $headers): NotifyData
    {
        $params = $this->parseFormRaw($rawBody);
        $status = $params['trade_status'] ?? '';
        $type = match ($status) {
            'TRADE_SUCCESS', 'TRADE_FINISHED' => NotifyData::EVT_PAY_SUCCESS,
            'REFUND_SUCCESS' => NotifyData::EVT_REFUND_SUCCESS,
            default => NotifyData::EVT_UNKNOWN,
        };
        $amountMinor = isset($params['total_amount'])
            ? (int)round(((float)$params['total_amount']) * 100) : null;
        $eventTime = null;
        if (!empty($params['notify_time'])) {
            $ts = strtotime($params['notify_time']);
            $eventTime = $ts === false ? null : $ts;
        }
        return new NotifyData(
            eventId: $params['trade_no'] . ':' . $status, // 支付宝无独立事件ID，用交易号+状态
            eventType: $type,
            outTradeNo: $params['out_trade_no'] ?? null,
            channelTradeNo: $params['trade_no'] ?? null,
            amountMinor: $amountMinor,
            currency: strtoupper($params['currency'] ?? 'CNY'),
            eventTime: $eventTime,
            raw: $params,
        );
    }

    /** 解析 form 原文（支付宝回调是 key=value&...，保留原始值） */
    private function parseFormRaw(string $raw): array
    {
        $out = [];
        parse_str($raw, $out); // 注意：生产可用更严格解析避免键覆盖，此处演示
        return $out;
    }
}
