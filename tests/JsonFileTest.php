<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Core\JsonFile;
use PHPUnit\Framework\TestCase;

final class JsonFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-json-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Folder::remove($this->dir);
    }

    public function testChangesAreStoredPrivatelyAndBuildOnEachOther(): void
    {
        $file = new JsonFile($this->dir . '/a/b.json');
        $this->assertSame([], $file->read());
        $file->update(fn(array $d): array => $d + ['x' => 'ä']);
        $file->update(fn(array $d): array => $d + ['y' => 2]);

        $this->assertSame(['x' => 'ä', 'y' => 2], new JsonFile($this->dir . '/a/b.json')->read());
        $this->assertSame(0o600, fileperms($this->dir . '/a/b.json') & 0o777);
    }

    public function testABrokenFileCountsAsEmptyAndInvalidUtf8DoesNotFail(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir . '/b.json', '{kaputt');
        $file = new JsonFile($this->dir . '/b.json');
        $this->assertSame([], $file->read());
        $file->update(fn(): array => ['x' => "a\xff"]);
        $this->assertSame("a\u{FFFD}", $file->read()['x']);
    }
}
