<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\SiteUrl;
use PHPUnit\Framework\TestCase;

final class SiteUrlTest extends TestCase
{
    public function testReadsTheAddressFromTheRequest(): void
    {
        $this->assertSame('https://example.org', SiteUrl::fromRequest(['HTTP_HOST' => 'Example.org', 'HTTPS' => 'on']));
        $this->assertSame('https://example.org', SiteUrl::fromRequest(['HTTP_HOST' => 'example.org', 'HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertSame('http://localhost:8080', SiteUrl::fromRequest(['HTTP_HOST' => 'localhost:8080', 'HTTPS' => 'off']));
    }

    public function testStrangeHostsFallBack(): void
    {
        $this->assertSame('http://localhost', SiteUrl::fromRequest([]));
        $this->assertSame('http://localhost', SiteUrl::fromRequest(['HTTP_HOST' => 'a.de/"><script>']));
        $this->assertSame('http://localhost', SiteUrl::fromRequest(['HTTP_HOST' => "a.de\r\nX: y"]));
    }
}
