<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\PageCache;
use PHPUnit\Framework\TestCase;

final class PageCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-cache-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testMissReturnsNull(): void
    {
        $this->assertNull(new PageCache($this->dir)->read('/blog/x'));
    }

    public function testRoundtrip(): void
    {
        $cache = new PageCache($this->dir);
        $cache->write('/blog/x', '<p>Hallo</p>');

        $this->assertSame('<p>Hallo</p>', $cache->read('/blog/x'));
        $this->assertNull($cache->read('/blog/y'));
    }

    public function testCacheFilesAreWorldReadableForTheWebserver(): void
    {
        $cache = new PageCache($this->dir);
        $cache->write('/', 'x');

        $this->assertSame('0644', substr(sprintf('%o', fileperms(glob($this->dir . '/*')[0])), -4));
    }

    public function testOverwriteLeavesNoTempFiles(): void
    {
        $cache = new PageCache($this->dir);
        $cache->write('/', 'eins');
        $cache->write('/', 'zwei');

        $this->assertSame('zwei', $cache->read('/'));
        $this->assertCount(1, glob($this->dir . '/*'));
    }

    public function testHostileUrlPathStaysInsideCacheDir(): void
    {
        $cache = new PageCache($this->dir);
        $cache->write('/../../etc/passwd', 'x');

        $this->assertCount(1, glob($this->dir . '/*'));
        $this->assertSame('x', $cache->read('/../../etc/passwd'));
    }

    public function testClearRemovesEverything(): void
    {
        $cache = new PageCache($this->dir);
        $cache->write('/a', '1');
        $cache->write('/b', '2');
        $cache->clear();

        $this->assertNull($cache->read('/a'));
        $this->assertNull($cache->read('/b'));
    }

    public function testClearOnMissingDirIsFine(): void
    {
        new PageCache($this->dir)->clear();

        $this->assertDirectoryDoesNotExist($this->dir);
    }


    public function testEntriesExpireWhenTheScheduledMomentPasses(): void
    {
        $now = 1000;
        $cache = new PageCache($this->dir, function () use (&$now): int {
            return $now;
        });
        $cache->write('/a', 'alt');
        $cache->expireAt(2000);

        $this->assertSame('alt', $cache->read('/a'));
        $now = 2000;
        $this->assertNull($cache->read('/a'));
        $this->assertNull($cache->read('/b'));
        $cache->write('/a', 'neu');
        $this->assertSame('neu', $cache->read('/a'), 'abgelaufene Marke darf nicht erneut greifen');
    }

    public function testExpireAtNullRemovesTheMark(): void
    {
        $now = 5000;
        $cache = new PageCache($this->dir, fn() => $now);
        $cache->write('/a', 'x');
        $cache->expireAt(1000);
        $cache->expireAt(null);

        $this->assertSame('x', $cache->read('/a'));
    }

    public function testTheCacheNeverOutlivesTheYearInTheFooter(): void
    {
        $now = (int) strtotime('2026-12-31 23:59:00');
        $cache = new PageCache($this->dir, function () use (&$now): int {
            return $now;
        });
        $cache->write('/', 'x');
        $cache->expireAt(null);
        $this->assertSame('x', $cache->read('/'));

        $now = (int) strtotime('2027-01-01 00:00:00');
        $this->assertNull($cache->read('/'));
    }

    public function testPagesOfAnotherModuleVersionAreNotServedButStillCleared(): void
    {
        $dir = sys_get_temp_dir() . '/blocc2-cachev-' . bin2hex(random_bytes(4));
        new PageCache($dir, version: 'a')->write('/', 'alt');

        $this->assertSame('alt', new PageCache($dir, version: 'a')->read('/'));
        $this->assertNull(new PageCache($dir, version: 'b')->read('/'));
        new PageCache($dir, version: 'b')->clear();
        $this->assertNull(new PageCache($dir, version: 'a')->read('/'));
        \Blocc\Core\Folder::remove($dir);
    }
}
