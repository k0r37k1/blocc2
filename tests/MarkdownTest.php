<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Views\Markdown;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    private function md(string $src): string
    {
        return new Markdown('example.org')->render($src);
    }

    public function testRendersBasicMarkdown(): void
    {
        $this->assertStringContainsString('<strong>fett</strong>', $this->md('Das ist **fett**.'));
    }

    public function testStripsRawHtml(): void
    {
        $html = $this->md("Hallo <script>alert(1)</script> <b>x</b>\n\n<div onclick=\"x()\">y</div>");

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<div', $html);
        $this->assertStringNotContainsString('onclick', $html);
    }

    public function testRemovesUnsafeLinks(): void
    {
        $html = $this->md('[klick](javascript:alert(1))');

        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function testTaskListBoxesHaveANameForScreenReaders(): void
    {
        $html = $this->md("- [ ] eins\n- [x] zwei\n\n`<input >`");
        $this->assertStringContainsString('<input aria-label="Offen" disabled', $html);
        $this->assertStringContainsString('<input aria-label="Erledigt" checked', $html);
        $this->assertSame(2, substr_count($html, 'aria-label'), 'Code bleibt unverändert');
    }

    public function testExternalLinksGetRelAndInternalDoNot(): void
    {
        $html = $this->md('[ext](https://other.test/x) [int](https://example.org/y) [rel](/blog/z)');
        preg_match_all('#<a [^>]*>#', $html, $m);
        $tags = [];
        foreach ($m[0] as $tag) {
            preg_match('#href="([^"]+)"#', $tag, $href);
            $tags[$href[1]] = $tag;
        }

        $this->assertStringContainsString('rel="noopener noreferrer"', $tags['https://other.test/x']);
        $this->assertStringNotContainsString('rel=', $tags['https://example.org/y']);
        $this->assertStringNotContainsString('rel=', $tags['/blog/z']);
    }

    public function testHeadingsGetAsciiIdsWithoutPermalinkAnchors(): void
    {
        $html = $this->md("## Größe & Maß\n\n## Größe & Maß");

        $this->assertStringContainsString('<h2 id="groesse-mass">Größe &amp; Maß</h2>', $html);
        $this->assertStringContainsString('<h2 id="groesse-mass-1">', $html);
        $this->assertStringNotContainsString('heading-permalink', $html);
    }

    public function testHeadingsNeverTakeAnIdThePageUsesItself(): void
    {
        $files = [...glob(__DIR__ . '/../themes/classic/*.latte') ?: [], __DIR__ . '/../modules/comments/liste.latte'];
        preg_match_all('/\sid="([a-z-]+)"/', implode('', array_map(file_get_contents(...), $files)), $m);
        $this->assertContains('comments', $m[1]);
        $this->assertContains('sidebar', $m[1]);

        foreach (array_unique([...$m[1], 'top']) as $id) {
            $this->assertStringContainsString("<h2 id=\"$id-1\">", $this->md("## $id"), 'in Markdown::RESERVED eintragen');
        }
    }

    public function testAHeadingWithoutLettersStillGetsAnId(): void
    {
        $this->assertStringContainsString('<h2 id="abschnitt">🎉</h2>', $this->md('## 🎉'));
        $this->assertStringContainsString('<h2 id="0">', $this->md('## 0'));
    }

    public function testTablesScrollInsideTheirOwnBox(): void
    {
        $this->assertStringContainsString('<div class="table-wrap" tabindex="0"><table>', $this->md("| a | b |\n|---|---|\n| 1 | 2 |"));
    }

    public function testTablesAndStrikethrough(): void
    {
        $html = $this->md("| a | b |\n|---|---|\n| 1 | 2 |\n\n~~weg~~");

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<del>weg</del>', $html);
    }

    public function testHighlightsCodeWithLightAndDarkTheme(): void
    {
        $html = $this->md("```php\n<?php echo 1;\n```");

        $this->assertStringContainsString('class="phiki', $html);
        $this->assertStringContainsString('--phiki-dark', $html);
    }

    public function testCodeBlocksAreKeyboardScrollable(): void
    {
        $html = $this->md("```php\necho 1;\n```\n\n```gibtsnicht\nfoo\n```");

        $this->assertSame(2, substr_count($html, '<pre tabindex="0"'));
        $this->assertSame(0, substr_count($html, '<pre class='));
    }

    public function testUnknownLanguageStillRendersCode(): void
    {
        $html = $this->md("```gibtsnicht\nfoo bar\n```");

        $this->assertStringContainsString('foo bar', $html);
        $this->assertStringContainsString('<pre', $html);
    }

    public function testDeepNestingDoesNotCrash(): void
    {
        $html = $this->md(str_repeat('> ', 5000) . 'tief');

        $this->assertStringContainsString('tief', $html);
    }


    public function testOutlineListsSecondAndThirdLevelHeadingsWithTheirIds(): void
    {
        $md = new Markdown('example.org');
        $html = $md->render("# Titel\n\n## Erster *Teil*\n\n#### Zu tief\n\n### Unterpunkt & mehr\n\n## Zweiter Teil");

        $this->assertSame([
            ['level' => 2, 'id' => 'erster-teil', 'text' => 'Erster Teil'],
            ['level' => 3, 'id' => 'unterpunkt-mehr', 'text' => 'Unterpunkt & mehr'],
            ['level' => 2, 'id' => 'zweiter-teil', 'text' => 'Zweiter Teil'],
        ], $md->outline($html));
    }
}
