<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Page;
use Blocc\Models\PageRepository;
use PHPUnit\Framework\TestCase;

final class PageRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-pages-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/page.md') ?: [] as $f) {
            unlink($f);
            rmdir(dirname($f));
        }
        is_dir($this->dir) && rmdir($this->dir);
    }

    public function testMissingFolderMeansNoPages(): void
    {
        $repo = new PageRepository($this->dir);

        $this->assertSame([], $repo->all());
        $this->assertNull($repo->find('impressum'));
    }

    public function testSavedPagesAreListedByOrderThenTitle(): void
    {
        $repo = new PageRepository($this->dir);
        $repo->save(new Page('b', 'Beta', 'x', false, false, 1));
        $repo->save(new Page('c', 'Anna', 'x', false, false, 1));
        $repo->save(new Page('a', 'Zuerst', 'x', false, false, 0));

        $this->assertSame(['a', 'c', 'b'], array_map(fn(Page $p) => $p->slug, $repo->all()));
        $this->assertSame('Beta', $repo->find('b')?->title);
        $this->assertTrue($repo->exists('b'));
        $this->assertFalse($repo->exists('nope'));
    }

    public function testBrokenPagesAreSkippedAndReported(): void
    {
        mkdir($this->dir . '/kaputt', 0o777, true);
        file_put_contents($this->dir . '/kaputt/page.md', 'kein frontmatter');
        $repo = new PageRepository($this->dir);

        $this->assertSame([], $repo->all());
        $this->assertCount(1, $repo->errors());
    }

    public function testRejectsInvalidAndReservedSlugs(): void
    {
        $repo = new PageRepository($this->dir);

        $this->assertTrue($repo->isReserved('archiv'));
        $this->assertTrue($repo->isReserved('admin'));
        $this->assertFalse($repo->isReserved('impressum'));
        $this->expectException(\InvalidArgumentException::class);
        $repo->save(new Page('../x', 'X', '', false, false, 0));
    }


    public function testDeleteRemovesThePageFolder(): void
    {
        $repo = new PageRepository($this->dir);
        $repo->save(new Page('a', 'A', 'x', false, false, 0));
        $repo->save(new Page('b', 'B', 'x', false, false, 0));

        $this->assertTrue($repo->delete('a'));

        $this->assertDirectoryDoesNotExist($this->dir . '/a');
        $this->assertNull($repo->find('a'));
        $this->assertNotNull($repo->find('b'));
        $this->assertFalse($repo->delete('a'));
        $this->assertFalse($repo->delete('../x'));
    }

    public function testDraftsAreOnlyVisibleToTheAdminView(): void
    {
        $repo = new PageRepository($this->dir);
        $repo->save(new Page('oeffentlich', 'Offen', 'x', true, true, 0));
        $repo->save(new Page('entwurf', 'Entwurf', 'x', true, true, 0, true));

        $this->assertSame(['oeffentlich'], array_map(fn(Page $p) => $p->slug, $repo->all()));
        $this->assertNull($repo->find('entwurf'));
        $this->assertCount(2, $repo->every());
        $this->assertSame('entwurf', $repo->get('entwurf')?->slug);
    }

    public function testAFolderWithAnInvalidNameIsReportedAndSkipped(): void
    {
        mkdir("$this->dir/Meine Seite", 0o755, true);
        file_put_contents("$this->dir/Meine Seite/page.md", "---\ntitle: T\n---\nText");
        $repo = new PageRepository($this->dir);

        $this->assertSame([], $repo->all());
        $this->assertStringContainsString('Meine Seite', $repo->errors()[0] ?? '');
    }
}
