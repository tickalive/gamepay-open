<?php

namespace Tests\Integration;

use app\service\gateway\Adapter\AlipayGateway;
use app\service\gateway\NotifyData;
use app\service\gateway\PurchaseRequest;
use app\service\notify\MysqlOrderStore;
use app\service\notify\NotifyIdempotency;
use app\service\notify\NotifyResult;
use app\service\notify\NotifyService;
use app\service\notify\SignatureVerifier;
use app\service\order\OrderStatus;
use app\service\order\TradeNoGenerator;
use app\service\reconcile\Discrepancy;
use app\service\reconcile\LedgerEntry;
use app\service\reconcile\Reconciler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;

/**
 * 真实数据库集成测试（连接 MySQL 8.0 + Redis 6.x 实实例）
 *
 * 与单测的区别：单测注入内存假存储/假 Redis；本测试用真 PDO 连独立 MySQL 实例、
 * 真 phpredis 连本地 Redis，验证 DDL、CAS、SETNX、Lua、状态机在真实存储上的行为。
 *
 * 安全约束：
 * - 只连环境变量指定的独立测试库（GAMEPAY_TEST_*），默认 gamepay_integration_test
 * - 所有订单号带 IT- 前缀，setUp/tearDown 清理，绝不碰生产库
 * - 若环境变量缺失/连不上，markTestSkipped 而非 fail（便于无 DB 环境跑单测）
 */
final class DatabaseIntegrationTest extends TestCase
{
    private static ?\PDO $pdo = null;
    private static ?\Redis $redis = null;
    private static bool $ready = false;
    private static string $skipReason = '';

    private const DDL_ORDERS = <<<'SQL'
CREATE TABLE IF NOT EXISTS payment_orders (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  out_trade_no    VARCHAR(32) NOT NULL COMMENT '业务订单号，对外唯一',
  gateway_code    VARCHAR(20) NOT NULL,
  amount_minor    BIGINT NOT NULL,
  currency        CHAR(3) NOT NULL,
  status          VARCHAR(24) NOT NULL DEFAULT 'CREATED',
  refunded_amount BIGINT NOT NULL DEFAULT 0,
  created_at      INT UNSIGNED NOT NULL,
  paid_at         INT UNSIGNED DEFAULT NULL,
  settled_at      INT UNSIGNED DEFAULT NULL,
  notified_at     INT UNSIGNED DEFAULT NULL,
  UNIQUE KEY uk_out_trade_no (out_trade_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

    private const DDL_EVENTS = <<<'SQL'
CREATE TABLE IF NOT EXISTS notify_events (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  gateway_code VARCHAR(20) NOT NULL,
  event_id     VARCHAR(128) NOT NULL,
  created_at   INT UNSIGNED NOT NULL,
  UNIQUE KEY uk_gateway_event (gateway_code, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('GAMEPAY_TEST_DB_HOST') ?: '127.0.0.1';
        $port = getenv('GAMEPAY_TEST_DB_PORT') ?: '3306';
        $db   = getenv('GAMEPAY_TEST_DB_NAME') ?: 'gamepay_integration_test';
        $user = getenv('GAMEPAY_TEST_DB_USER') ?: 'root';
        $pass = getenv('GAMEPAY_TEST_DB_PASS') ?: '';

        try {
            self::$pdo = new \PDO(
                "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4",
                $user, $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]
            );
            self::$pdo->exec(self::DDL_ORDERS);
            self::$pdo->exec(self::DDL_EVENTS);
        } catch (\Throwable $e) {
            self::$skipReason = 'MySQL 不可用: ' . $e->getMessage();
            return;
        }

        try {
            self::$redis = new \Redis();
            $rh = getenv('GAMEPAY_TEST_REDIS_HOST') ?: '127.0.0.1';
            $rp = (int)(getenv('GAMEPAY_TEST_REDIS_PORT') ?: 6379);
            if (!self::$redis->connect($rh, $rp, 2.0)) {
                throw new \RuntimeException('redis connect failed');
            }
        } catch (\Throwable $e) {
            self::$skipReason = 'Redis 不可用: ' . $e->getMessage();
            return;
        }

        self::$ready = true;
    }

    protected function setUp(): void
    {
        if (!self::$ready) {
            $this->markTestSkipped(self::$skipReason);
        }
        // 每个测试前清理 IT- 数据，保证独立
        self::$pdo->exec("DELETE FROM payment_orders WHERE out_trade_no LIKE 'IT-%'");
        self::$pdo->exec("DELETE FROM notify_events WHERE event_id LIKE 'IT-%'");
    }

    protected function tearDown(): void
    {
        if (!self::$ready) {
            return;
        }
        self::$pdo->exec("DELETE FROM payment_orders WHERE out_trade_no LIKE 'IT-%'");
        self::$pdo->exec("DELETE FROM notify_events WHERE event_id LIKE 'IT-%'");
        // 清理本测试族用过的 Redis key（单号序列 + 幂等占位）
        $keys = self::$redis->keys('gp:*');
        foreach ($keys as $k) {
            if (str_contains($k, 'IT') || str_ends_with($k, ':01') || str_ends_with($k, ':04')) {
                self::$redis->del($k);
            }
        }
    }

    private function seedOrder(string $no, int $minor, string $cur, string $status = 'PAYING'): void
    {
        $stmt = self::$pdo->prepare(
            'INSERT INTO payment_orders (out_trade_no, gateway_code, amount_minor, currency, status, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$no, 'alipay', $minor, $cur, $status, time()]);
    }

    private function orderRow(string $no): ?array
    {
        $stmt = self::$pdo->prepare('SELECT * FROM payment_orders WHERE out_trade_no = ?');
        $stmt->execute([$no]);
        $r = $stmt->fetch();
        return $r === false ? null : $r;
    }

    /** 真 Redis 执行 Lua 的回调（phpredis eval） */
    private function redisEval(string $script, array $keys, array $args): int
    {
        return (int)self::$redis->eval($script, array_merge($keys, $args), count($keys));
    }

    // ---------------- 场景 1：DDL + 真实 CRUD ----------------
    public function testRealMysqlCrudAndUniqueKey(): void
    {
        $this->seedOrder('IT-CRUD-001', 1999, 'CNY');
        $row = $this->orderRow('IT-CRUD-001');
        $this->assertSame('1999', (string)$row['amount_minor']);
        $this->assertSame('PAYING', $row['status']);

        // 唯一键生效：重复 out_trade_no 必须失败
        $dup = false;
        try {
            $this->seedOrder('IT-CRUD-001', 1, 'CNY');
        } catch (\PDOException $e) {
            $dup = str_contains($e->getMessage(), 'Duplicate') || str_contains($e->getMessage(), '1062');
        }
        $this->assertTrue($dup, 'out_trade_no 唯一约束应阻止重复插入');
    }

    // ---------------- 场景 2：CAS 状态流转（真 affected_rows）----------------
    public function testCasTransitionWithRealAffectedRows(): void
    {
        $store = new MysqlOrderStore(self::$pdo);
        $this->seedOrder('IT-CAS-001', 500, 'USD', 'PAYING');

        // 合法前驱：PAYING -> SUCCESS
        $ok = $store->transition('IT-CAS-001', OrderStatus::SUCCESS, OrderStatus::predecessorsFor(OrderStatus::SUCCESS));
        $this->assertTrue($ok);
        $this->assertSame(OrderStatus::SUCCESS, $this->orderRow('IT-CAS-001')['status']);

        // 重复流转（SUCCESS 不在 SUCCESS 的前驱里）：affected_rows=0，返回 false（幂等收口依据）
        $again = $store->transition('IT-CAS-001', OrderStatus::SUCCESS, OrderStatus::predecessorsFor(OrderStatus::SUCCESS));
        $this->assertFalse($again, '终态重复流转应影响 0 行');

        // 乱序保护：CREATED 订单不能直接 SUCCESS
        $this->seedOrder('IT-CAS-002', 500, 'USD', 'CREATED');
        $bad = $store->transition('IT-CAS-002', OrderStatus::SUCCESS, OrderStatus::predecessorsFor(OrderStatus::SUCCESS));
        $this->assertFalse($bad, 'CREATED 不应能直接跳到 SUCCESS');
        $this->assertSame('CREATED', $this->orderRow('IT-CAS-002')['status']);
    }

    // ---------------- 场景 3：退款金额累加（真 SQL +=）----------------
    public function testRefundAccumulatesNotOverwrite(): void
    {
        $store = new MysqlOrderStore(self::$pdo);
        $this->seedOrder('IT-REF-001', 10000, 'CNY', 'SUCCESS');

        $store->addRefundedAmount('IT-REF-001', 3000);
        $store->addRefundedAmount('IT-REF-001', 2000);
        $this->assertSame('5000', (string)$this->orderRow('IT-REF-001')['refunded_amount'], '两次退款应累加而非覆盖');
    }

    // ---------------- 场景 4：真 Redis Lua 单号 + SETNX 幂等 ----------------
    public function testRealRedisSequenceAndIdempotency(): void
    {
        // Lua 原子序列：连发 3 个号，序列严格递增
        $gen = new TradeNoGenerator(3, fn($s, $k, $a) => $this->redisEval($s, $k, $a), 'Asia/Shanghai');
        $n1 = TradeNoGenerator::parse($gen->next('04'));
        $n2 = TradeNoGenerator::parse($gen->next('04'));
        $n3 = TradeNoGenerator::parse($gen->next('04'));
        $this->assertSame($n1['sequence'] + 1, $n2['sequence']);
        $this->assertSame($n2['sequence'] + 1, $n3['sequence']);

        // 真 Redis key 存在（证明 Lua 在真实存储执行）
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Ymd');
        $this->assertGreaterThan(0, self::$redis->exists("gp:seq:{$today}:04"));

        // SETNX 幂等：同一 event 只能抢到一次
        $idem = new NotifyIdempotency(fn($s, $k, $a) => $this->redisEval($s, $k, $a));
        $this->assertTrue($idem->claim('alipay', 'IT-EVT-001'));
        $this->assertFalse($idem->claim('alipay', 'IT-EVT-001'), '重复 event 不应再次抢到');
        $idem->release('alipay', 'IT-EVT-001');
        $this->assertTrue($idem->claim('alipay', 'IT-EVT-001'), '释放后应可重抢');
    }

    // ---------------- 场景 5：回调全链路端到端（真 DB + 真 Redis + 真验签）----------------
    private string $privKey = '';
    private string $pubKey = '';

    private function alipayGateway(): AlipayGateway
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);
        return new AlipayGateway('app-id', $this->privKey, $this->pubKey, $http, true);
    }

    private function signedNotify(string $no, string $amount): string
    {
        $params = [
            'out_trade_no' => $no,
            'trade_no' => 'ALI-IT-X',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => $amount,
            'currency' => 'CNY',
            'notify_time' => date('Y-m-d H:i:s'),
        ];
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        openssl_sign(implode('&', $parts), $sign, $this->privKey, OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($sign);
        return http_build_query($params);
    }

    public function testNotifyEndToEndWithRealStorage(): void
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $this->privKey);
        $this->pubKey = openssl_pkey_get_details($res)['key'];

        $no = 'IT-E2E-001';
        $this->seedOrder($no, 100, 'CNY', 'PAYING'); // 1.00 元 = 100 分

        $service = new NotifyService(
            new NotifyIdempotency(fn($s, $k, $a) => $this->redisEval($s, $k, $a)),
            new SignatureVerifier(),
            new MysqlOrderStore(self::$pdo),
        );
        $gw = $this->alipayGateway();
        $raw = $this->signedNotify($no, '1.00');

        $r1 = $service->handle($gw, $raw, []);
        $this->assertSame(NotifyResult::OK, $r1->code);
        $this->assertSame('PROCESSED', $r1->message);
        $this->assertSame(OrderStatus::SUCCESS, $this->orderRow($no)['status'], '真 DB 中订单应变为 SUCCESS');

        // 重复回调：幂等 + 状态幂等双重保证，回 2xx 但不重复处理
        $r2 = $service->handle($gw, $raw, []);
        $this->assertSame(NotifyResult::OK, $r2->code);
        $this->assertSame('DUPLICATE_IGNORED', $r2->message);
        $this->assertSame(OrderStatus::SUCCESS, $this->orderRow($no)['status']);
    }

    // ---------------- 场景 6：真实 DB 订单 → 对账器逐笔比对 ----------------
    public function testReconcileFromRealDbOrders(): void
    {
        $this->seedOrder('IT-REC-001', 5000, 'CNY', 'SUCCESS');
        $this->seedOrder('IT-REC-002', 3000, 'CNY', 'SUCCESS');

        // 从真 DB 读出本地订单，转成 LedgerEntry
        $stmt = self::$pdo->prepare("SELECT * FROM payment_orders WHERE out_trade_no LIKE 'IT-REC-%' ORDER BY out_trade_no");
        $stmt->execute();
        $local = [];
        foreach ($stmt->fetchAll() as $row) {
            $local[] = new LedgerEntry(
                $row['out_trade_no'], (int)$row['amount_minor'], $row['currency'],
                $row['status'], (int)$row['created_at']
            );
        }

        // 渠道账单：001 金额一致；002 金额少 1 分；003 渠道多一笔
        $channel = [
            new LedgerEntry('IT-REC-001', 5000, 'CNY', 'SUCCESS', time()),
            new LedgerEntry('IT-REC-002', 2999, 'CNY', 'SUCCESS', time()),
            new LedgerEntry('IT-REC-003', 1000, 'CNY', 'SUCCESS', time()),
        ];

        $report = (new Reconciler())->reconcile($local, $channel);
        $byType = $report->countByType();
        $this->assertSame(2, $report->matchedCount);
        $this->assertSame(1, $byType[Discrepancy::AMOUNT_MISMATCH] ?? 0, '001 匹配、002 金额差 1 分');
        $this->assertSame(1, $byType[Discrepancy::ONLY_CHANNEL] ?? 0, '渠道多一笔 003');
        $this->assertFalse($report->isBalanced());
    }

    public static function tearDownAfterClass(): void
    {
        // 只 DROP 测试表里的测试前缀数据；结构保留供下次跑（不删库，避免影响同实例其他用途）
        if (self::$ready) {
            self::$pdo->exec("DELETE FROM payment_orders WHERE out_trade_no LIKE 'IT-%'");
            self::$pdo->exec("DELETE FROM notify_events WHERE event_id LIKE 'IT-%'");
        }
        self::$pdo = null;
        self::$redis = null;
    }
}
