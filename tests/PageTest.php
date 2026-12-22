<?php declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Page;
use PHPUnit\Framework\TestCase;

final class PageTest extends TestCase
{
    public function testParsesFrontmatterAndBody(): void
    {
        $page = Page::parse('impressum', "---\ntitle: Impressum\nnav: true\nfooter: true\norder: 3\n---\nAngaben");

        $this->assertSame('impressum', $page->slug);
        $this->assertSame('Impressum', $page->title);
        $this->assertTrue($page->nav);
        $this->assertTrue($page->footer);
        $this->assertSame(3, $page->order);
        $this->assertSame('Angaben', $page->body);
    }

    public function testFlagsDefaultToOffAndOrderToZero(): void
    {
        $page = Page::parse('x', "---\ntitle: X\n---\nText");

        $this->assertFalse($page->nav);
        $this->assertFalse($page->footer);
        $this->assertSame(0, $page->order);
    }

    public function testMissingTitleOrFrontmatterThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Page::parse('x', "---\nnav: true\n---\nText");
    }

    public function testRoundtrip(): void
    {
        $page = new Page('ueber-mich', 'Über: mich "hier"', 'Text --- mit Strichen', true, false, 2);

        $this->assertEquals($page, Page::parse('ueber-mich', $page->toMarkdown()));
    }

    public function testDraftFlagSurvivesTheRoundTripAndIsOmittedWhenFalse(): void
    {
        $draft = Page::parse('d', "---\ntitle: D\ndraft: true\n---\nText");

        $this->assertTrue($draft->draft);
        $this->assertTrue(Page::parse('d', $draft->toMarkdown())->draft);
        $this->assertFalse(Page::parse('x', "---\ntitle: X\n---\nText")->draft);
        $this->assertStringNotContainsString('draft', (new Page('x', 'X', 'Text', false, false, 0))->toMarkdown());
    }
}
