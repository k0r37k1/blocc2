<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Csrf;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    public function testTokenIsRandomHexAndStablePerSession(): void
    {
        $session = [];
        $token = Csrf::token($session);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertSame($token, Csrf::token($session));
        $other = [];
        $this->assertNotSame($token, Csrf::token($other));
    }

    public function testValidAcceptsOnlyTheSessionsToken(): void
    {
        $session = [];
        $token = Csrf::token($session);

        $this->assertTrue(Csrf::valid($session, $token));
        $this->assertFalse(Csrf::valid($session, str_repeat('a', 64)));
        $this->assertFalse(Csrf::valid($session, ''));
        $this->assertFalse(Csrf::valid($session, null));
    }

    public function testNothingIsValidWithoutASessionToken(): void
    {
        $this->assertFalse(Csrf::valid([], ''));
        $this->assertFalse(Csrf::valid([], null));
        $this->assertFalse(Csrf::valid([], 'x'));
    }
}
