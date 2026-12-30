<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Shield;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShieldTest extends TestCase
{
    #[DataProvider('attacks')]
    public function testAttacksAreRecognised(string $uri, int $status, string $kind): void
    {
        $this->assertSame($kind, Shield::attack($uri, $status));
    }

    /** @return iterable<array{string, int, string}> */
    public static function attacks(): iterable
    {
        yield ['/?file=../../config/local.php', 200, 'traversal'];
        yield ['/?file=..%2f..%2fetc%2fpasswd', 200, 'traversal'];
        yield ['/?file=%252e%252e%252fconfig', 200, 'traversal'];
        yield ['/blog/%2e%2e%2f%2e%2e%2fconfig', 404, 'traversal'];
        yield ['/?a[b]=..\\..\\x', 200, 'traversal'];
        yield ['/?p=php://filter/convert.base64-encode/resource=index', 200, 'injection'];
        yield ['/?p=x%00.php', 200, 'injection'];
        yield ['/?%ADd+auto_prepend_file%3dphp://input', 200, 'injection'];
        yield ['/?x=%3C?php%20system(1)', 200, 'injection'];
        yield ['/?x=%3Cscript%3Ealert(1)', 200, 'injection'];
        yield ['/.env', 404, 'probe'];
        yield ['/.git/config', 404, 'probe'];
        yield ['/wp-login.php', 404, 'probe'];
        yield ['/blog/shell.php', 404, 'probe'];
        yield ['/_ignition/execute-solution', 404, 'probe'];
        yield ['/backup.sql.gz', 404, 'probe'];
        yield ['/phpMyAdmin/', 404, 'probe'];
    }

    #[DataProvider('harmless')]
    public function testOrdinaryRequestsAreNeverAnAttack(string $uri, int $status): void
    {
        $this->assertNull(Shield::attack($uri, $status));
    }

    /** @return iterable<array{string, int}> */
    public static function harmless(): iterable
    {
        yield ['/', 200];
        yield ['/cabin/arts', 404];
        yield ['/suche?q=../../etc/passwd', 200];
        yield ['/suche/?q=%3Cscript%3E', 301];
        yield ['/suche?q=%3C?php+echo+php://input', 200];
        yield ['/blog/die-env-datei', 200];
        yield ['/blog/tippfehler', 404];
        yield ['/?utm_source=newsletter&ref=https://example.org/a..b', 200];
        yield ['/?text=und+so+weiter...', 200];
        yield ['/.well-known/security.txt', 404];
        yield ['/index.php', 404];
        yield ['/wp-login.php', 301];
        yield ['/wp-content/uploads/altes-bild.jpg', 404];
        yield ['/apple-touch-icon.png', 404];
        yield ['//', 404];
        yield ['/%ff', 404];
    }
}
