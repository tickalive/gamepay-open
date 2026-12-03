# 路由与分库分表设计（原创）

> 版本 v0.1 | 2026-12-03 | 对应任务 1.1.3 / 1.1.4
> 合规前提：**思想可复用，表达必须原创**。本文所有表名、字段名、DDL 结构、配置格式均为全新设计，
> 路由与分片规则均为本项目的独立设计，配置格式见下文。

---

## 第一部分：多通道路由（1.1.3）

### 1. 设计思想（合法复用）

按 **地区 / 金额 / 成功率 / 费率** 选路——这是支付行业通用思想，可自由使用。

### 2. 原创表达（落地形态）

| 维度 | 本实现 | 设计说明 |
|---|---|---|
| 配置载体 | PHP 值对象 `RouteCandidate` 数组 | 非任何 DB 表/配置节结构 |
| 字段命名 | `gatewayCode / supportedRegions / successRate / feeRate` | 全新命名，非 `channel_rate` 系 |
| 评分公式 | `w_success × 成功率 + w_fee × (1 − 费率)`，默认 0.7/0.3 | 原创公式 |
| 决策结果 | `RouteDecision(selectedGateway, ranked, reason)` | 全新结构 |

代码：`app/service/router/{RouteCandidate,RouteRequest,RouteDecision,WeightedRouter}.php`
测试：`tests/unit/WeightedRouterTest.php`（8 例）

### 3. 关键决策

1. **成功率权重高于费率（0.7 vs 0.3）**：到账确定性优先于成本。费率权重可由调用方覆盖。
2. **未知成功率按 0.5 中性处理**：既不奖励也不惩罚，避免新通道被误判。
3. **同分按 gatewayCode 字典序**：保证路由可复现，便于排查。
4. **无可行候选直接降级**（返回 null + reason），由上层决定兜底（人工/默认通道），不静默选错。
5. **费率/成功率数据由调用方注入**：本仓库不内置任何运营数据。

### 4. 扩展边界（不在本仓库）

- 动态成功率反馈闭环（按实时回调结果调整权重）
- 时段路由、灰度流量分配、熔断联动
- 费率表与通道运营数据（由接入方提供）

---

## 第二部分：分库分表（1.1.4）

### 5. 分片思想（合法复用）

按用户标识哈希分片、订单号携带分片路由信息——这是通用思想，可用。

### 6. 原创 DDL（全新设计）

> ⚠️ 以下表名、字段名、索引组合均为原创设计，与任何既有支付库不共享表达。

#### 6.1 分片路由表（逻辑表 → 物理分片的映射，存于配置库）

```sql
-- 原创表名：shard_map（非任何既有 shard_*_route 表）
CREATE TABLE `shard_map` (
  `map_id`        SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '逻辑分片号 0..N-1',
  `ds_key`        VARCHAR(32)  NOT NULL COMMENT '数据源逻辑键（对应连接池配置名）',
  `table_suffix`  VARCHAR(8)   NOT NULL COMMENT '物理表后缀，如 00 / 01',
  `weight`        TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '路由权重（扩容灰度用）',
  `status`        TINYINT NOT NULL DEFAULT 1 COMMENT '1=启用 0=停用',
  PRIMARY KEY (`map_id`),
  UNIQUE KEY `uk_ds_suffix` (`ds_key`, `table_suffix`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='原创：分片映射表';
```

#### 6.2 订单主表（按逻辑分片建物理表 `trade_order_{suffix}`）

```sql
-- 原创表名：trade_order_00 / trade_order_01 ...（非 orders / pay_order 等既有命名）
CREATE TABLE `trade_order_00` (
  `pk`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '内部主键，永不对外',
  `biz_no`         VARCHAR(28)  NOT NULL COMMENT '分段业务单号，对外/传渠道/对账',
  `buyer_ref`      VARCHAR(64)  NOT NULL COMMENT '买家侧标识',
  `shard_key`      SMALLINT UNSIGNED NOT NULL COMMENT '分片号，冗余落库便于核对',
  `status_code`    VARCHAR(16)  NOT NULL COMMENT '状态码（对应 OrderStatus）',
  `amount_minor`   BIGINT NOT NULL COMMENT '金额，最小单位整数',
  `currency_code`  CHAR(3)      NOT NULL COMMENT 'ISO 4217',
  `created_utc`    INT UNSIGNED NOT NULL COMMENT '创建时间 UNIX 秒（UTC）',
  `paid_utc`       INT UNSIGNED DEFAULT NULL COMMENT '支付成功 UTC 秒',
  `settled_utc`    INT UNSIGNED DEFAULT NULL COMMENT '结算 UTC 秒',
  `biz_date`       DATE         NOT NULL COMMENT '按渠道时区算好的业务日期（对账用，#32）',
  PRIMARY KEY (`pk`),
  UNIQUE KEY `uk_biz_no` (`biz_no`),
  KEY `idx_buyer` (`buyer_ref`, `created_utc`),
  KEY `idx_bizdate` (`biz_date`, `status_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='原创：订单分片表';
```

#### 6.3 支付流水表（`payment_attempt_{suffix}`，一单 N 条）

```sql
CREATE TABLE `payment_attempt_00` (
  `pk`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `biz_no`         VARCHAR(28)  NOT NULL COMMENT '关联 trade_order.biz_no',
  `attempt_seq`    SMALLINT UNSIGNED NOT NULL COMMENT '第几次支付尝试',
  `gateway_code`   VARCHAR(24)  NOT NULL,
  `channel_txn`    VARCHAR(96)  DEFAULT NULL COMMENT '渠道交易号，回调时可得',
  `state`          VARCHAR(16)  NOT NULL,
  `created_utc`    INT UNSIGNED NOT NULL,
  PRIMARY KEY (`pk`),
  UNIQUE KEY `uk_biz_attempt` (`biz_no`, `attempt_seq`),
  KEY `idx_channel_txn` (`channel_txn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='原创：支付流水分片表';
```

### 7. 分片策略（原创设计）

```
shard = crc32(buyer_ref) % N          // N = 逻辑分片数，如 16
物理位置 = shard_map[shard] → (ds_key, table_suffix)
```

| 决策 | 理由 |
|---|---|
| 按 `buyer_ref` 哈希而非订单号 | 同一买家的订单落同一片，便于查询与风控；订单号是结果不是输入 |
| `shard_key` 冗余落库 | 分片号随记录存储，迁移/核对时无需重算，也避免哈希算法变更影响历史数据 |
| `biz_no` 唯一索引在各分片内 | **注意**：分片键必须含在每个唯一索引中（MySQL 分区约束）——本方案用"分表"而非"分区"，`biz_no` 全局唯一由号段生成器保证（见 `TradeNoGenerator`），分片内唯一索引即可 |
| 时间字段全 UTC 秒 + `biz_date` 显式落库 | 规避 #32 时区指纹坑：查询时现算的日期建不了索引也无法人工核对 |
| 扩容用 `shard_map.weight` 灰度 | 双倍扩容时先迁移一半权重，平滑过渡 |

### 8. 与原设计的表达差异（合规自查）

| 项 | 原系统（禁用） | 本设计（原创） |
|---|---|---|
| 表名 | `orders` / `channel_rate` / `shard_*_route` | `trade_order_*` / `payment_attempt_*` / `shard_map` |
| 时间字段 | 本地时间 datetime | UNIX 秒 UTC + `biz_date` DATE |
| 分片路由 | 复制既有路由表结构 | `crc32 % N` + 独立映射表 |
| 金额 | 可能浮点 | 一律最小单位整数 `BIGINT` |

> **自查结论**：思想层（哈希分片、单号路由）为行业通用；表达层（表名/字段/DDL/索引组合）全新设计，不构成对既有代码的复制。

---

## 9. 落地状态

| 项 | 状态 |
|---|---|
| 路由引擎代码 + 8 例测试 | ✅ 本仓库 `app/service/router/` + `tests/unit/WeightedRouterTest.php` |
| 分表 DDL 设计 | ✅ 本文（文档产出，物理建表由客户按自身规模执行） |
| 动态路由引擎 / 费率数据 | 不在本仓库 |
