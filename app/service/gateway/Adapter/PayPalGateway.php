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
 * PayPal 通道适配器（沙箱 / 生产可切换）
 *
 * 只做协议翻译：OAuth2 token、REST 下单/查单/退款、webhook 事件解析。
 * 业务判断（金额核对、状态流转、幂等）一律交给上层 NotifyService。
 *
 * 密钥来源：客户自带 clientId/secret（合规边界，本系统不存储）。
 */
final class PayPalGateway extends AbstractGateway
{
    private const SANDBOX_BASE = 'https://api-m.sandbox.paypal.com';
    private const LIVE_BASE = 'https://api-m.paypal.com';

    private ?string $token = null;
    private int $tokenExpireAt = 0;

    public function __construct(
        private readonly string $clientId,
        private readonly string $secret,
        ClientInterface $http,
        bool $sandbox = true,
        private readonly string $webhookId = '',
    ) {
        parent::__construct($http, $sandbox);
    }

    public function code(): string
    {
        return 'paypal';
    }

    private function base(): string
    {
        return $this->sandbox ? self::SANDBOX_BASE : self::LIVE_BASE;
    }

    /**
     * OAuth2 client credentials 换 token，带进程内缓存（避免每单都换）
     */
    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->tokenExpireAt - 60) {
            return $this->token;
        }
        $resp = $this->http->request('POST', $this->base() . '/v1/oauth2/token', [
            'auth' => [$this->clientId, $this->secret],
            'form_params' => ['grant_type' => 'client_credentials'],
            'headers' => ['Accept' => 'application/json'],
        ]);
        $data = $this->json($resp);
        $this->token = $data['access_token'] ?? '';
        $this->tokenExpireAt = time() + (int)($data['expires_in'] ?? 0);
        if ($this->token === '') {
            throw new \RuntimeException('PayPal token 获取失败');
        }
        return $this->token;
    }

    private function authHeader(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->accessToken(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    public function purchase(PurchaseRequest $req): PurchaseResponse
    {
        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $req->outTradeNo,
                'description' => $req->subject,
                'amount' => [
                    'currency_code' => strtoupper($req->currency),
                    'value' => $this->toMajor($req->amountMinor, 2),
                ],
            ]],
            'application_context' => [
                'return_url' => $req->returnUrl,
                'cancel_url' => $req->returnUrl,
            ],
        ];
        // 幂等键走 PayPal 的 PayPal-Request-Id 头，用业务订单号（#10）
        $resp = $this->http->request('POST', $this->base() . '/v2/checkout/orders', [
            'headers' => $this->authHeader() + ['PayPal-Request-Id' => $req->getIdempotencyKey()],
            'json' => $payload,
        ]);
        $data = $this->json($resp);
        $orderId = $data['id'] ?? '';
        $approve = '';
        foreach ($data['links'] ?? [] as $link) {
            if (($link['rel'] ?? '') === 'approve') {
                $approve = $link['href'] ?? '';
                break;
            }
        }
        return new PurchaseResponse(
            success: $orderId !== '',
            channelTradeNo: $orderId ?: null,
            redirectUrl: $approve ?: null,
            errorCode: $orderId ? null : 'CREATE_FAILED',
        );
    }

    public function query(string $channelTradeNo): QueryResponse
    {
        $resp = $this->http->request('GET', $this->base() . '/v2/checkout/orders/' . rawurlencode($channelTradeNo), [
            'headers' => $this->authHeader(),
        ]);
        $data = $this->json($resp);
        $status = $data['status'] ?? '';
        if ($status === 'NOT_FOUND' || $status === '') {
            return new QueryResponse(QueryResponse::NOT_FOUND, errorCode: 'NOT_FOUND');
        }
        $amountMinor = null;
        $currency = null;
        $pu = $data['purchase_units'][0]['amount'] ?? [];
        if (isset($pu['value'], $pu['currency_code'])) {
            $currency = strtoupper($pu['currency_code']);
            $scale = $this->scaleFor($currency);
            $amountMinor = (int)round(((float)$pu['value']) * (10 ** $scale));
        }
        return new QueryResponse(
            result: QueryResponse::FOUND,
            rawStatus: $status,
            amountMinor: $amountMinor,
            currency: $currency,
        );
    }

    public function refund(RefundRequest $req): RefundResponse
    {
        // 退款需要 capture id；这里约定 extra['capture_id'] 由上层查单后填入
        $captureId = $req->extra['capture_id'] ?? $req->channelTradeNo;
        $resp = $this->http->request('POST', $this->base() . '/v1/payments/captures/' . rawurlencode($captureId) . '/refund', [
            'headers' => $this->authHeader() + ['PayPal-Request-Id' => $req->refundNo],
            'json' => [
                'amount' => [
                    'currency_code' => strtoupper($req->currency),
                    'value' => $this->toMajor($req->amountMinor, $this->scaleFor($req->currency)),
                ],
                'note_to_payer' => $req->reason ?: null,
            ],
        ]);
        $data = $this->json($resp);
        $status = strtoupper($data['status'] ?? 'PENDING');
        $mapped = match ($status) {
            'COMPLETED' => RefundResponse::SUCCESS,
            'FAILED', 'DECLINED' => RefundResponse::FAILED,
            default => RefundResponse::PENDING,
        };
        return new RefundResponse(
            status: $mapped,
            channelRefundNo: $data['id'] ?? null,
        );
    }

    /**
     * PayPal webhook 验签：调官方 verify-webhook-signature API（字节原文回传）
     */
    public function verifyNotifyRaw(string $rawBody, array $headers): bool
    {
        $this->rawOrThrow($rawBody);
        $h = $this->normalizeHeaders($headers);
        $required = ['PAYPAL-TRANSMISSION-ID', 'PAYPAL-TRANSMISSION-TIME', 'PAYPAL-TRANSMISSION-SIG', 'PAYPAL-CERT-URL', 'PAYPAL-AUTH-ALGO'];
        foreach ($required as $k) {
            if (empty($h[$k])) {
                return false;
            }
        }
        if ($this->webhookId === '') {
            return false; // 未配置 webhook id，拒绝一切回调
        }
        $resp = $this->http->request('POST', $this->base() . '/v1/notifications/verify-webhook-signature', [
            'headers' => $this->authHeader(),
            'json' => [
                'transmission_id' => $h['PAYPAL-TRANSMISSION-ID'],
                'transmission_time' => $h['PAYPAL-TRANSMISSION-TIME'],
                'cert_url' => $h['PAYPAL-CERT-URL'],
                'auth_algo' => $h['PAYPAL-AUTH-ALGO'],
                'transmission_sig' => $h['PAYPAL-TRANSMISSION-SIG'],
                'webhook_id' => $this->webhookId,
                'webhook_event' => json_decode($rawBody, true),
            ],
        ]);
        $data = $this->json($resp);
        return strtoupper($data['verification_status'] ?? '') === 'SUCCESS';
    }

    public function parseNotify(string $rawBody, array $headers): NotifyData
    {
        $raw = $this->rawOrThrow($rawBody);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('PayPal 回调非 JSON');
        }
        $eventType = $data['event_type'] ?? 'UNKNOWN';
        $resource = $data['resource'] ?? [];
        $type = match ($eventType) {
            'PAYMENT.CAPTURE.COMPLETED', 'CHECKOUT.ORDER.APPROVED' => NotifyData::EVT_PAY_SUCCESS,
            'PAYMENT.CAPTURE.REFUNDED' => NotifyData::EVT_REFUND_SUCCESS,
            'CUSTOMER.DISPUTE.CREATED' => NotifyData::EVT_DISPUTE,
            default => NotifyData::EVT_UNKNOWN,
        };
        $amountMinor = null;
        $currency = null;
        if (isset($resource['amount']['value'], $resource['amount']['currency_code'])) {
            $currency = strtoupper($resource['amount']['currency_code']);
            $amountMinor = (int)round(((float)$resource['amount']['value']) * (10 ** $this->scaleFor($currency)));
        }
        $eventTime = null;
        if (!empty($data['create_time'])) {
            $ts = strtotime($data['create_time']);
            $eventTime = $ts === false ? null : $ts;
        }
        return new NotifyData(
            eventId: $data['id'] ?? '',
            eventType: $type,
            outTradeNo: $resource['reference_id'] ?? ($resource['custom_id'] ?? null),
            channelTradeNo: $resource['id'] ?? null,
            amountMinor: $amountMinor,
            currency: $currency,
            eventTime: $eventTime,
            raw: $data,
        );
    }

    private function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[strtoupper($k)] = is_array($v) ? implode(',', $v) : (string)$v;
        }
        return $out;
    }

    private function scaleFor(string $currency): int
    {
        // 日元/韩元无小数位（#32 多币种）
        return in_array(strtoupper($currency), ['JPY', 'KRW'], true) ? 0 : 2;
    }
}
