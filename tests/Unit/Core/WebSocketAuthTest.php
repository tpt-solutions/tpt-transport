<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use TPT\Core\WebSocketServer;

/**
 * The socket authenticates browsers from the auth cookie in the handshake, and refuses origins
 * that are not allowed. These tests exercise those helpers without a database or a live socket.
 */
#[CoversClass(WebSocketServer::class)]
class WebSocketAuthTest extends TestCase
{
    private WebSocketServer $server;

    protected function setUp(): void
    {
        $this->server = (new \ReflectionClass(WebSocketServer::class))->newInstanceWithoutConstructor();
    }

    private function call(string $method, array $args)
    {
        $m = new \ReflectionMethod(WebSocketServer::class, $method);
        return $m->invokeArgs($this->server, $args);
    }

    public function testCookieValueFindsTheNamedCookieAmongOthers(): void
    {
        $header = 'theme=dark; auth_token=abc.def.ghi; other=1';
        $this->assertSame('abc.def.ghi', $this->call('cookieValue', [$header, 'auth_token']));
    }

    public function testCookieValueDoesNotMatchAPrefixedName(): void
    {
        $this->assertNull($this->call('cookieValue', ['auth_token_backup=xyz', 'auth_token']));
    }

    public function testCookieValueIsNullWhenAbsentOrEmpty(): void
    {
        $this->assertNull($this->call('cookieValue', ['', 'auth_token']));
        $this->assertNull($this->call('cookieValue', ['auth_token=', 'auth_token']));
    }

    public function testCookieValueIsUrlDecoded(): void
    {
        $this->assertSame('a+b=c', $this->call('cookieValue', ['auth_token=a%2Bb%3Dc', 'auth_token']));
    }

    public function testAnOriginFromAllowedOriginsIsAccepted(): void
    {
        $first = trim(explode(',', ALLOWED_ORIGINS)[0]);
        $this->assertTrue($this->call('isAllowedOrigin', [$first]));
    }

    public function testAnUnlistedOriginIsRefused(): void
    {
        $this->assertFalse($this->call('isAllowedOrigin', ['http://evil.example']));
    }

    public function testOriginMatchingIsExact(): void
    {
        $first = trim(explode(',', ALLOWED_ORIGINS)[0]);
        $this->assertFalse($this->call('isAllowedOrigin', [$first . '.evil.example']));
    }
}
