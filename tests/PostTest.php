<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Post;
use PHPUnit\Framework\TestCase;

final class PostTest extends TestCase
{
    private const RAW = <<<'MD'
        ---
        title: Hallo Welt
        date: 2026-12-21
        tags: [php, blog]
        summary: Kurz und gut.
        ---
        # Überschrift

        Text mit **fett**.
        MD;

    public function testParsesFrontmatterAndBody(): void
    {
        $post = Post::parse('hallo-welt', self::dedent(self::RAW));

        $this->assertSame('hallo-welt', $post->slug);
        $this->assertSame('Hallo Welt', $post->title);
        $this->assertSame('2026-12-21', $post->date->format('Y-m-d'));
        $this->assertSame(['php', 'blog'], $post->tags);
        $this->assertSame('Kurz und gut.', $post->summary);
        $this->assertFalse($post->draft);
        $this->assertStringStartsWith('# Überschrift', $post->body);
    }

    public function testDateWithTime(): void
    {
        $post = Post::parse('x', "---\ntitle: T\ndate: 2026-12-21 14:30\n---\nText");

        $this->assertSame('2026-12-21 14:30', $post->date->format('Y-m-d H:i'));
    }

    public function testDefaults(): void
    {
        $post = Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\nText");

        $this->assertSame([], $post->tags);
        $this->assertSame('', $post->summary);
        $this->assertFalse($post->draft);
        $this->assertNull($post->updated);
    }

    public function testDraftFlag(): void
    {
        $post = Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\ndraft: true\n---\nText");

        $this->assertTrue($post->draft);
    }

    public function testReadingMinutesRoundsUpWithMinimumOne(): void
    {
        $short = Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\nzwei Wörter");
        $long = Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\n" . str_repeat('wort ', 450));

        $this->assertSame(1, $short->readingMinutes());
        $this->assertSame(3, $long->readingMinutes());
    }

    public function testMissingFrontmatterThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Post::parse('x', 'Nur Text');
    }

    public function testMissingTitleThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Post::parse('x', "---\ndate: 2026-01-02\n---\nText");
    }

    public function testInvalidDateThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Post::parse('x', "---\ntitle: T\ndate: kein-datum\n---\nText");
    }

    public function testToMarkdownRoundtripsIncludingAwkwardCharacters(): void
    {
        $post = new Post(
            'x',
            'Titel: mit "Quotes" & Doppelpunkt # und Raute',
            new \DateTimeImmutable('2026-12-21 14:30'),
            new \DateTimeImmutable('2026-12-22 09:00'),
            ['PHP', 'Über uns', '123'],
            'Zusammenfassung: noch ein Doppelpunkt',
            true,
            "# H\n\nText mit --- im Text\n",
        );

        $this->assertEquals($post, Post::parse('x', $post->toMarkdown()));
    }

    public function testToMarkdownWritesShortDateAtMidnightAndOmitsEmptyFields(): void
    {
        $md = new Post('x', 'T', new \DateTimeImmutable('2026-12-21'), null, [], '', false, 'Text')->toMarkdown();

        $this->assertStringContainsString("date: '2026-12-21'\n", $md);
        foreach (['tags', 'summary', 'draft', 'updated'] as $key) {
            $this->assertStringNotContainsString("$key:", $md);
        }
    }

    public function testToMarkdownNormalizesLineEndings(): void
    {
        $md = new Post('x', 'T', new \DateTimeImmutable('2026-12-21'), null, [], '', false, "a\r\nb")->toMarkdown();

        $this->assertStringNotContainsString("\r", $md);
    }

    private static function dedent(string $s): string
    {
        return (string) preg_replace('/^ {8}/m', '', $s);
    }


    public function testCategoryIsParsedAndDefaultsToEmpty(): void
    {
        $this->assertSame('Reisen', Post::parse('x', "---\ntitle: T\ndate: 2026-12-21\ncategory: Reisen\n---\nText")->category);
        $this->assertSame('', Post::parse('x', "---\ntitle: T\ndate: 2026-12-21\n---\nText")->category);
    }

    public function testCategoryRoundtripsAndIsOmittedWhenEmpty(): void
    {
        $with = new Post('x', 'T', new \DateTimeImmutable('2026-12-21'), null, [], '', false, 'Text', 'Küche & Garten');
        $this->assertEquals($with, Post::parse('x', $with->toMarkdown()));
        $this->assertStringNotContainsString('category', new Post('x', 'T', new \DateTimeImmutable('2026-12-21'), null, [], '', false, 'Text')->toMarkdown());
    }


    public function testCoverImageAndAltAreParsedAndRoundtrip(): void
    {
        $post = Post::parse('x', "---\ntitle: T\ndate: 2026-12-21\nimage: strand-1a2b3c4d\nimage_alt: Ein Strand bei Sonnenaufgang\n---\nText");

        $this->assertSame('strand-1a2b3c4d', $post->image);
        $this->assertSame('Ein Strand bei Sonnenaufgang', $post->imageAlt);
        $this->assertEquals($post, Post::parse('x', $post->toMarkdown()));
        $this->assertSame('', Post::parse('x', "---\ntitle: T\ndate: 2026-12-21\n---\nText")->image);
    }


    public function testExcerptPrefersTheSummary(): void
    {
        $post = Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\nsummary: Meine Kurzfassung\n---\nText");

        $this->assertSame('Meine Kurzfassung', $post->excerpt());
    }

    public function testExcerptIsPlainTextFromTheBodyCutAtAWordBoundary(): void
    {
        $body = "## Titel im Text\n\nDas ist **fett** und [ein Link](https://a.de) mit `code`. ![Bild](/x.webp)\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n```php\necho 1;\n```\n\n" . str_repeat('Wort ', 80);
        $post = Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\n$body");

        $excerpt = $post->excerpt();

        $this->assertStringStartsWith('Titel im Text Das ist fett und ein Link mit code.', $excerpt);
        $this->assertStringNotContainsString('echo 1', $excerpt);
        $this->assertStringNotContainsString('|', $excerpt);
        $this->assertStringNotContainsString('**', $excerpt);
        $this->assertStringNotContainsString('](', $excerpt);
        $this->assertStringEndsWith('…', $excerpt);
        $this->assertLessThanOrEqual(161, mb_strlen($excerpt));
        $this->assertDoesNotMatchRegularExpression('/\s…$/u', $excerpt);
    }

    public function testExcerptDropsTablesButKeepsSentencesWithPipes(): void
    {
        $excerpt = fn(string $body): string => Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\n$body")->excerpt();

        $this->assertSame('|Betrag| ist nie negativ.', $excerpt('|Betrag| ist nie negativ.'));
        $this->assertSame('Davor. Danach.', $excerpt("Davor.\n\na | b\n--- | :-:\n1 | 2\n3 | 4\n\nDanach."));
        $this->assertSame('Davor. Danach.', $excerpt("Davor.\r\n\r\n| a |\r\n|---|\r\n| 1 |\r\n\r\nDanach."));
    }

    public function testShortBodiesAreNotTruncatedAndEmptyOnesGiveNothing(): void
    {
        $this->assertSame('Kurzer Text', Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\nKurzer Text")->excerpt());
        $this->assertSame('', Post::parse('x', "---\ntitle: T\ndate: 2026-01-02\n---\n")->excerpt());
    }

    public function testAliasesSurviveTheRoundTripAndWithChangesOnlyWhatIsGiven(): void
    {
        $post = Post::parse('neu', "---\ntitle: T\ndate: 2026-01-01\naliases: [alt, aelter]\n---\nText");

        $this->assertSame(['alt', 'aelter'], $post->aliases);
        $this->assertSame(['alt', 'aelter'], Post::parse('neu', $post->toMarkdown())->aliases);
        $copy = $post->with(slug: 'kopie', aliases: []);
        $this->assertSame('kopie', $copy->slug);
        $this->assertSame([], $copy->aliases);
        $this->assertSame('T', $copy->title);
        $this->assertStringNotContainsString('aliases', $copy->toMarkdown());
    }

    public function testBrokenFrontmatterNamesThePost(): void
    {
        foreach (["title: [offen", 'nur ein Satz'] as $yaml) {
            try {
                Post::parse('kaputt', "---\n$yaml\n---\nText");
                $this->fail('sollte abgelehnt werden');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('kaputt: Frontmatter ungültig', $e->getMessage());
            }
        }
    }
}
