# 生产装配说明（PRODUCTION-SETUP）

> 本文件说明如何把回调链路接上真实依赖。**所有密钥客户自带**，本系统不存储商户密钥（合规边界）。

## 1. 容器绑定订单存储

webman 支持在 `config/container.php` 里绑定接口实现（若版本无此文件，可在 `start.php` 里绑定）：

```php
// config/container.php
return [
    app\service\notify\OrderStoreInterface::class =>
        function () {
            $pdo = new PDO(
                'mysql:host=127.0.0.1;dbname=gamepay;charset=utf8mb4',
                getenv('DB_USER'),
                getenv('DB_PASS'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            return new app\service\notify\MysqlOrderStore($pdo);
        },
];
```

## 2. Redis 配置

`config/redis.php`（webman 默认已有），确保 `support\Redis::eval()` 可用。幂等 key 保留 7 天。

## 3. 环境变量（客户自带密钥，绝不入库/入代码）

```bash
export GATEWAY_SANDBOX=false          # 生产设 false
export PAYPAL_CLIENT_ID=...           # 客户申请
export PAYPAL_SECRET=...
export PAYPAL_WEBHOOK_ID=...
export ALIPAY_APP_ID=...
export ALIPAY_PRIVATE_KEY="-----BEGIN PRIVATE KEY-----..."
export ALIPAY_PUBLIC_KEY="-----BEGIN PUBLIC KEY-----..."
export DB_USER=...
export DB_PASS=...
```

> 私钥含换行，建议用 `.env` 文件 + `vlucas/phpdotenv`，或密钥管理服务（KMS），不要写进进程环境变量 history。

## 4. 建表 SQL（原创设计，非任何既有结构）

```sql
CREATE TABLE payment_orders (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  out_trade_no    VARCHAR(32) NOT NULL COMMENT '业务订单号，对外唯一',
  gateway_code    VARCHAR(20) NOT NULL COMMENT '通道标识',
  amount_minor    BIGINT NOT NULL COMMENT '金额，最小单位整数',
  currency        CHAR(3) NOT NULL,
  status          VARCHAR(24) NOT NULL DEFAULT 'CREATED',
  refunded_amount BIGINT NOT NULL DEFAULT 0 COMMENT '累计退款，累加不覆盖',
  created_at      INT UNSIGNED NOT NULL,
  paid_at         INT UNSIGNED DEFAULT NULL COMMENT 'UTC 秒',
  settled_at      INT UNSIGNED DEFAULT NULL,
  notified_at     INT UNSIGNED DEFAULT NULL,
  UNIQUE KEY uk_out_trade_no (out_trade_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 回调事件幂等表（DB 层兜底，与 Redis 双保险）
CREATE TABLE notify_events (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  gateway_code VARCHAR(20) NOT NULL,
  event_id     VARCHAR(128) NOT NULL,
  created_at   INT UNSIGNED NOT NULL,
  UNIQUE KEY uk_gateway_event (gateway_code, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

> 时间字段只存 UTC 秒（#32），展示层再转时区；四个时间显式命名，便于对账。

## 5. 回调路径

- `POST /notify/paypal`
- `POST /notify/alipay`

PayPal 控制台 / 支付宝开放平台配置异步通知地址为上述 URL。回调 403 表示验签/业务校验失败，2xx 表示已处理。
