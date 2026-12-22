<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Views\Qr;
use PHPUnit\Framework\TestCase;

final class QrTest extends TestCase
{
    private const URI = 'otpauth://totp/Blog:admin?secret=JBSWY3DPEHPK3PXP&issuer=Blog';

    public function testSvgIsDarkOnWhiteWithAQuietZoneAndAName(): void
    {
        $svg = Qr::svg(self::URI, 'QR-Code & mehr');

        $this->assertNotFalse(simplexml_load_string($svg), 'gültiges XML');
        $this->assertStringContainsString('role="img" aria-label="QR-Code &amp; mehr"', $svg);
        $this->assertStringContainsString('fill="#fff"', $svg);
        $this->assertStringContainsString('M4 4h7v1', $svg, 'das Suchmuster beginnt nach vier Modulen Rand');
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $svg);
    }
}
