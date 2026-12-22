<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    /** RFC 6238, Anhang B (SHA-1, Secret "12345678901234567890", 8 Stellen). */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** @return iterable<string, array{int, string}> */
    public static function rfcVectors(): iterable
    {
        yield 't=59' => [59, '94287082'];
        yield 't=1111111109' => [1111111109, '07081804'];
        yield 't=1111111111' => [1111111111, '14050471'];
        yield 't=1234567890' => [1234567890, '89005924'];
        yield 't=2000000000' => [2000000000, '69279037'];
        yield 't=20000000000' => [20000000000, '65353130'];
    }

    #[DataProvider('rfcVectors')]
    public function testMatchesRfc6238Vectors(int $time, string $expected): void
    {
        $this->assertSame($expected, Totp::code(self::RFC_SECRET, $time, digits: 8));
    }

    public function testSixDigitsIsTheTailOfTheEightDigitCode(): void
    {
        $this->assertSame('287082', Totp::code(self::RFC_SECRET, 59));
    }

    public function testVerifyReturnsTheMatchingTimeStep(): void
    {
        $this->assertSame(1, Totp::verify(self::RFC_SECRET, '287082', 59));
        $this->assertNull(Totp::verify(self::RFC_SECRET, '000000', 59));
    }

    public function testVerifyToleratesOneStepOfClockDriftButNotTwo(): void
    {
        $code = Totp::code(self::RFC_SECRET, 59);          // Schritt 1

        $this->assertSame(1, Totp::verify(self::RFC_SECRET, $code, 59 + 30));
        $this->assertSame(1, Totp::verify(self::RFC_SECRET, $code, 59 - 30));
        $this->assertNull(Totp::verify(self::RFC_SECRET, $code, 59 + 90));
    }

    public function testVerifyRejectsMalformedInput(): void
    {
        foreach (['', '12345', '1234567', 'abcdef', '287 082', "287082\n"] as $bad) {
            $this->assertNull(Totp::verify(self::RFC_SECRET, $bad, 59), var_export($bad, true));
        }
    }

    public function testGeneratedSecretIsBase32AndUnique(): void
    {
        $a = Totp::generateSecret();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $a);
        $this->assertNotSame($a, Totp::generateSecret());
        $this->assertSame(6, strlen(Totp::code($a, time())));
    }

    public function testInvalidSecretThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Totp::code('0189!', 59);
    }

    public function testProvisioningUri(): void
    {
        $uri = Totp::uri('JBSWY3DPEHPK3PXP', 'admin@kopfsalat', 'Kopfsalat Blog');

        $this->assertSame(
            'otpauth://totp/Kopfsalat%20Blog:admin%40kopfsalat?secret=JBSWY3DPEHPK3PXP&issuer=Kopfsalat%20Blog&algorithm=SHA1&digits=6&period=30',
            $uri,
        );
    }

    public function testAnEmptySecretIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Totp::code(' ', 1_800_000_000);
    }
}
