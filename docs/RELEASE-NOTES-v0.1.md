# v0.1-open-core · Release Notes

游戏级支付网关核心层首个可用版本。

## 安装

```bash
git clone --branch v0.1-open-core git@github.com:tickalive/gamepay-open.git
cd gamepay-open
composer install --no-interaction
composer test
```

## 包含内容

- 通道抽象层 `GatewayInterface` + PayPal / 支付宝示例适配器
- 订单状态机（含 UNKNOWN 态、CAS 流转、终态不可改写）
- 字节层验签 + SETNX 幂等 + 回调编排 Controller
- 加权路由引擎（规则由调用方注入）、基础对账工具
- 数据库集成测试（需 MySQL / Redis）

## 验证

单元测试与数据库集成测试全部通过；`composer audit` 零漏洞。

## 许可

MIT。
