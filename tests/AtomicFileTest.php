<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\AtomicFile;
use PHPUnit\Framework\TestCase;

final class AtomicFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-atomic-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $rm = static function (string $d) use (&$rm): void {
            foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) {
                if (!in_array(basename($f), ['.', '..'], true)) {
                    is_dir($f) ? $rm($f) : unlink($f);
                }
            }
            is_dir($d) && rmdir($d);
        };
        $rm($this->dir);
    }

    public function testCreatesMissingDirectoriesAndWritesContent(): void
    {
        AtomicFile::write($this->dir . '/a/b/c.txt', 'Hallo');

        $this->assertSame('Hallo', file_get_contents($this->dir . '/a/b/c.txt'));
    }

    public function testOverwritesAndLeavesNoTempFiles(): void
    {
        AtomicFile::write($this->dir . '/x.txt', 'eins');
        AtomicFile::write($this->dir . '/x.txt', 'zwei');

        $this->assertSame('zwei', file_get_contents($this->dir . '/x.txt'));
        $this->assertSame(['x.txt'], array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])));
    }

    public function testFileIsReadableByTheWebserver(): void
    {
        AtomicFile::write($this->dir . '/x.txt', 'x');

        $this->assertSame('0644', substr(sprintf('%o', fileperms($this->dir . '/x.txt')), -4));
    }

    public function testPrivateModeForSecrets(): void
    {
        AtomicFile::write($this->dir . '/secret.json', '{}', 0o600);

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/secret.json')), -4));
    }

    public function testAFailedWriteThrowsAndLeavesNothingBehind(): void
    {
        $dir = sys_get_temp_dir() . '/blocc2-atomic-' . bin2hex(random_bytes(4));
        mkdir("$dir/ordner", 0o755, true);
        file_put_contents("$dir/datei", 'alt');
        // Erst liegt am Ziel ein Ordner, dann ist der Zielordner selbst eine Datei.
        foreach (["$dir/ordner" => 'nicht schreibbar', "$dir/datei/neu.txt" => 'nicht anlegbar'] as $path => $message) {
            try {
                @AtomicFile::write($path, 'neu');
                $this->fail('sollte scheitern');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertSame('alt', file_get_contents("$dir/datei"));
        $this->assertSame([], glob("$dir/.tmp*"), 'keine Reste');
        \Blocc\Core\Folder::remove($dir);
    }
}
