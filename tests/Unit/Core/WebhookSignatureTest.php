<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use TPT\Core\WebhookDispatcher;

#[CoversClass(WebhookDispatcher::class)]
class WebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';
    private const BODY = '{"type":"trip.completed","data":{"trip_id":"t1"}}';

    public function testSignatureVerifiesAtTheSignedTime(): void
    {
        $now = 1796293443;
        $header = WebhookDispatcher::signature(self::SECRET, self::BODY, $now);
        $this->assertTrue(WebhookDispatcher::verify(self::SECRET, self::BODY, $header, $now));
    }

    public function testTamperedBodyIsRejected(): void
    {
        $now = 1796293443;
        $header = WebhookDispatcher::signature(self::SECRET, self::BODY, $now);
        $this->assertFalse(WebhookDispatcher::verify(self::SECRET, self::BODY . ' ', $header, $now));
    }

    public function testWrongSecretIsRejected(): void
    {
        $now = 1796293443;
        $header = WebhookDispatcher::signature('whsec_other', self::BODY, $now);
        $this->assertFalse(WebhookDispatcher::verify(self::SECRET, self::BODY, $header, $now));
    }

    public function testStaleSignatureIsRejected(): void
    {
        $signed = 1796293443;
        $header = WebhookDispatcher::signature(self::SECRET, self::BODY, $signed);
        $this->assertFalse(WebhookDispatcher::verify(self::SECRET, self::BODY, $header, $signed + 301));
        $this->assertTrue(WebhookDispatcher::verify(self::SECRET, self::BODY, $header, $signed + 300));
    }

    public function testMalformedHeaderIsRejected(): void
    {
        $this->assertFalse(WebhookDispatcher::verify(self::SECRET, self::BODY, 'v1=abc', 1));
        $this->assertFalse(WebhookDispatcher::verify(self::SECRET, self::BODY, '', 1));
    }
}
