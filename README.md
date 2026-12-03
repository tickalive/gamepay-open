# gamepay

游戏级支付网关核心层 —— 基于 **webman 2.x + PHP 8.1+** 的协议适配与订单状态编排组件。

> 设计取向：**通道与密钥由接入方自备**。本系统只做协议适配与订单状态编排，不持有资金、不代管商户密钥、不硬编码任何通道凭据。

---

## 特性

| 能力 | 实现 | 位置 |
|---|---|---|
| 通道抽象 | 统一 `GatewayInterface`，适配器只做协议翻译、不做业务判断 | `app/service/gateway/` |
| 示例适配器 | PayPal（OAuth2 + v2 下单/查单/退款/Webhook 验签）、支付宝（RSA2 + wap 下单/查单/退款/回调验签） | `Adapter/` |
| 订单状态机 | CREATED→PAYING→SUCCESS/UNKNOWN/FAILED + 退款态，CAS 流转、终态不可改写 | `app/service/order/OrderStatus.php` |
| UNKNOWN 防双充 | 渠道结果不确定时进 UNKNOWN，禁止重复入账 | 同上 |
| 分段单号 | Redis Lua 原子取号（日期 + INCR + 过期），业务单号与渠道单号双 ID | `TradeNoGenerator.php` |
| 字节层验签 | 全程使用 `rawBody()` 原始字节，7 项校验 + 时间戳防重放 | `app/service/notify/SignatureVerifier.php` |
| 回调幂等 | SETNX + 释放重试，重复通知回 2xx 让渠道停止重发 | `NotifyIdempotency.php` |
| 金额精度 | 最小单位整数运算，杜绝浮点累加误差 | `support/helpers.php` |

---

## 快速开始

### 环境要求

- PHP >= 8.1（含 `ext-json`）
- Composer 2.x
- Redis（幂等与单号生成需要；跑单测不需要）
- MySQL（生产订单存储；跑单测不需要）

### 安装与测试（5 分钟，无需任何密钥）

```bash
git clone git@github.com:tickalive/gamepay-open.git
cd gamepay-open
composer install --no-interaction
composer test
```

单元测试全部使用模拟适配器与内存桩，**不需要 PayPal / 支付宝密钥，也不需要 Redis / MySQL**。这是验证代码完整性的最快方式。

### 生产装配（需要你的通道与密钥）

生产环境需提供三样外部依赖，详见 [`docs/PRODUCTION-SETUP.md`](docs/PRODUCTION-SETUP.md)：

1. **环境变量**：在 `.env` 或进程环境中设置通道密钥（见下表），密钥由你自己申请、自己持有。
2. **Redis**：供 `NotifyIdempotency` 与 `TradeNoGenerator` 使用。
3. **订单存储**：实现 `OrderStoreInterface` 并绑定到容器（仓库提供 `MysqlOrderStore` 参考实现 + DDL）。

| 变量 | 说明 |
|---|---|
| `GATEWAY_SANDBOX` | `true`=沙箱，`false`=生产 |
| `PAYPAL_CLIENT_ID` / `PAYPAL_SECRET` / `PAYPAL_WEBHOOK_ID` | PayPal 应用凭据 |
| `ALIPAY_APP_ID` / `ALIPAY_PRIVATE_KEY` / `ALIPAY_PUBLIC_KEY` | 支付宝应用私钥与支付宝公钥 |

> 私钥含换行，建议用 `.env` + `vlucas/phpdotenv` 或 KMS，不要写进 shell history。`.env` 已在 `.gitignore` 中。

---

## 使用示例

### 发起支付

```php
use app\service\gateway\GatewayFactory;
use app\service\gateway\PurchaseRequest;

$gateway = GatewayFactory::make('paypal');   // 或 'alipay'

$resp = $gateway->purchase(new PurchaseRequest(
    outTradeNo: 'GP202612030001',      // 你的业务订单号
    amountMinor: 1999,                 // 19.99 USD，最小单位整数
    currency: 'USD',
    subject: 'Game Coins',
    returnUrl: 'https://your.site/pay/return',
    notifyUrl: 'https://your.site/notify/paypal',
));

if ($resp->success) {
    // 跳转型用 redirectUrl，表单型用 formHtml
    header('Location: ' . $resp->redirectUrl);
}
```

> `idempotencyKey` 默认取 `outTradeNo`，**不要用浏览器传来的 request_id**——可被伪造/重放。

### 接收回调

回调入口已内置 Controller：`POST /notify/{gateway}`，webman 路由由 `#[Post]` 注解注册。

```php
// app/controller/NotifyController.php 已实现：
// 1. rawBody() 取原始字节
// 2. 适配器验签（协议层）
// 3. 金额/币种核对 + 幂等 + CAS 状态流转（业务层）
// 4. 按结果返回 200 success / 403 / 500
```

你只需在 webman 启动时绑定 `OrderStoreInterface` 并配置 Redis（见 `docs/PRODUCTION-SETUP.md`）。

---

## 架构与边界

完整设计见 [`docs/architecture.md`](docs/architecture.md)。

| 本仓库包含 | 不包含（商业版本） |
|---|---|
| 通道适配器、签名验签、回调编排、订单状态机、分段单号、基础工具 | 多通道路由引擎、反欺诈、高并发分片路由、完整对账系统 |

---

## 测试

```bash
composer test                    # 全量
composer test:unit               # 仅单元测试
composer test:integration        # 数据库集成测试（需 MySQL/Redis）
composer audit                   # 依赖安全审计
```

单元测试无需任何外部服务；数据库集成测试环境变量配置见 `docs/测试报告-v0.3-数据库集成.md`。

---

## License

[MIT](LICENSE) —— MIT 仅覆盖本仓库内的代码。
