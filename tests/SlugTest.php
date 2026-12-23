<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Slug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SlugTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function cases(): iterable
    {
        yield 'umlauts' => ['Über Größe & Maß', 'ueber-groesse-mass'];
        yield 'uppercase umlaut' => ['ÄÖÜ', 'aeoeue'];
        yield 'punctuation collapses' => ['Hallo,   Welt!!!', 'hallo-welt'];
        yield 'trims dashes' => ['--Test--', 'test'];
        yield 'accents' => ['Café déjà vu', 'cafe-deja-vu'];
        yield 'digits kept' => ['PHP 8.5 ist da', 'php-8-5-ist-da'];
        yield 'empty stays empty' => ['!!!', ''];
    }

    #[DataProvider('cases')]
    public function testSlugify(string $input, string $expected): void
    {
        $this->assertSame($expected, Slug::make($input));
    }


    public function testNonLatinTextGetsAStableHashSlugInsteadOfNothing(): void
    {
        $slug = Slug::make('日本語');

        $this->assertMatchesRegularExpression('/^x-[0-9a-f]{8}$/', $slug);
        $this->assertSame($slug, Slug::make('日本語'));
        $this->assertNotSame($slug, Slug::make('中文'));
    }

    public function testShortCutsBetweenWords(): void
    {
        $this->assertSame('kurz', Slug::short('Kurz'));
        $this->assertSame(rtrim(str_repeat('wort-', 16), '-'), Slug::short(str_repeat('Wort ', 40)));
        $this->assertSame(str_repeat('a', 80), Slug::short(str_repeat('a', 300)), 'ein einziges langes Wort wird hart gekürzt');
    }

    public function testValidAcceptsOnlyWhatMayBecomeAFolderName(): void
    {
        $this->assertTrue(Slug::valid('ein-beitrag-2'));
        foreach (['', '../x', 'Ä', 'a b', "a\n", 'A'] as $bad) {
            $this->assertFalse(Slug::valid($bad), json_encode($bad) ?: '');
        }
    }
}
