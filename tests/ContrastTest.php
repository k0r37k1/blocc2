<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Contrast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContrastTest extends TestCase
{
    public function testBlackOnWhiteIsTwentyOne(): void
    {
        self::assertEqualsWithDelta(21.0, Contrast::ratio('#000000', '#ffffff'), 0.001);
    }

    public function testSameColorIsOne(): void
    {
        self::assertEqualsWithDelta(1.0, Contrast::ratio('#336699', '#336699'), 0.001);
    }

    public function testOrderDoesNotMatter(): void
    {
        self::assertSame(Contrast::ratio('#075985', '#ffffff'), Contrast::ratio('#ffffff', '#075985'));
    }

    /** WCAG-Beispiel: #767676 auf Weiß ist die hellste Graustufe, die 4,5:1 knapp erreicht. */
    public function testKnownBoundaryGray(): void
    {
        self::assertEqualsWithDelta(4.54, Contrast::ratio('#767676', '#ffffff'), 0.01);
        self::assertTrue(Contrast::passes('#767676', '#ffffff'));
        self::assertFalse(Contrast::passes('#777777', '#ffffff'));
    }

    public function testShortAndUppercaseHexAreAccepted(): void
    {
        self::assertEqualsWithDelta(Contrast::ratio('#000000', '#ffffff'), Contrast::ratio('#000', '#FFF'), 0.001);
    }

    #[DataProvider('invalid')]
    public function testInvalidHexIsRejected(string $value): void
    {
        self::assertFalse(Contrast::isHex($value));
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'ohne Raute' => ['336699'];
        yield 'falsche Länge' => ['#33669'];
        yield 'kein Hex' => ['#33669z'];
        yield 'leer' => [''];
        yield 'CSS-Einschleusung' => ['#fff;background:url(x)'];
    }

    public function testRatioOfInvalidHexThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Contrast::ratio('rot', '#ffffff');
    }
}
