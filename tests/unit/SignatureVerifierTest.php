<?php

namespace Tests\unit;

use app\service\notify\SignatureVerifier;
use PHPUnit\Framework\TestCase;

/**
 * 验签回归测试
 * 覆盖 #17 字节层验签 / #31 改金额改币种必须被拒 / 防重放
 */
final class SignatureVerifierTest extends TestCase
{
    private SignatureVerifier $verifier;
    private string $secret = 'client_owned_secret_key';

    protected function setUp(): void
    {
        $this->verifier = new SignatureVerifier();
    }

    public function testValidSignature(): void
    {
        $raw = '{"amount":64800,"currency":"USD","order":"20261128040000123"}';
        $sign = hash_hmac('sha256', $raw, $this->secret);
        $this->assertTrue($this->verifier->verify($raw, $sign, $this->secret));
    }

    public function testReserializationBreaksSignature(): void
    {
        // #17：json_decode 再 encode，键序/转义变了，签名对不上
        $raw = '{"amount":19.90,"note":"中文","url":"a/b"}';
        $sign = hash_hmac('sha256', $raw, $this->secret);
        $rebuilt = json_encode(json_decode($raw, true));
        $this->assertNotSame($raw, $rebuilt);
        $this->assertFalse($this->verifier->verify($rebuilt, $sign, $this->secret));
    }

    public function testWrongSecretRejected(): void
    {
        $raw = 'amount=100';
        $sign = hash_hmac('sha256', $raw, $this->secret);
        $this->assertFalse($this->verifier->verify($raw, $sign, 'wrong_secret'));
    }

    public function testAmountAndCurrencyMismatchDetected(): void
    {
        // #31：验签通过但仍要比对业务字段
        $errors = $this->verifier->checkBusiness(
            callbackAmountMinor: 64800,   // 被篡改成 648 元
            orderAmountMinor: 100,
            callbackCurrency: 'USD',
            orderCurrency: 'USD'
        );
        $this->assertContains('AMOUNT_MISMATCH', $errors);

        $errors = $this->verifier->checkBusiness(100, 100, 'CNY', 'USD');
        $this->assertContains('CURRENCY_MISMATCH', $errors);
    }

    public function testReplayWindow(): void
    {
        $now = time();
        $this->assertTrue($this->verifier->withinWindow($now - 60, 300));
        $this->assertFalse($this->verifier->withinWindow($now - 3600, 300));
    }
}
