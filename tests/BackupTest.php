<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Backup;
use PHPUnit\Framework\TestCase;

final class BackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-backup-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/posts/a', 0o777, true);
        file_put_contents($this->dir . '/posts/a/post.md', 'Beitrag');
        file_put_contents($this->dir . '/posts/.versteckt', 'geheim');
        file_put_contents($this->dir . '/settings.json', '{}');
    }

    protected function tearDown(): void
    {
        $rm = static function (string $d) use (&$rm): void {
            foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) {
                if (!in_array(basename($f), ['.', '..'], true)) {
                    is_dir($f) ? $rm($f) : unlink($f);
                }
            }
            rmdir($d);
        };
        $rm($this->dir);
    }

    /** @return array<string, string> */
    private function entries(string $file): array
    {
        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($file));
        $out = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $out[(string) $archive->getNameIndex($i)] = (string) $archive->getFromIndex($i);
        }
        $archive->close();
        unlink($file);

        return $out;
    }

    public function testZipsFoldersAndSingleFilesUnderTheirPrefixAndSkipsHiddenFiles(): void
    {
        $zip = new Backup(['content/posts' => $this->dir . '/posts', 'content/settings.json' => $this->dir . '/settings.json', 'content/leer' => $this->dir . '/gibt-es-nicht'])->create();

        $this->assertSame(['content/posts/a/post.md' => 'Beitrag', 'content/settings.json' => '{}'], $this->entries($zip));
    }

    public function testAnEmptyBackupIsStillAValidZip(): void
    {
        $this->assertSame([], $this->entries(new Backup([])->create()));
    }

    private function zip(array $entries): string
    {
        $file = $this->dir . '/in.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $file;
    }

    private function backup(): Backup
    {
        return new Backup(['content/posts' => $this->dir . '/posts', 'content/settings.json' => $this->dir . '/settings.json']);
    }

    public function testRestorePutsFilesBackWhereTheyBelongAndKeepsWhatIsNotInTheZip(): void
    {
        $zip = $this->zip(['content/posts/a/post.md' => 'Neu', 'content/posts/b/post.md' => 'Zweiter', 'content/settings.json' => '{"title":"X"}']);
        file_put_contents($this->dir . '/posts/c.md', 'bleibt');

        $result = $this->backup()->restore($zip);

        $this->assertSame(['restored' => 3, 'skipped' => 0], $result);
        $this->assertSame('Neu', file_get_contents($this->dir . '/posts/a/post.md'));
        $this->assertSame('Zweiter', file_get_contents($this->dir . '/posts/b/post.md'));
        $this->assertSame('{"title":"X"}', file_get_contents($this->dir . '/settings.json'));
        $this->assertSame('bleibt', file_get_contents($this->dir . '/posts/c.md'));
    }

    public function testRestoreSkipsEverythingOutsideTheKnownPlacesAndAnythingExecutable(): void
    {
        $zip = $this->zip([
            'content/posts/ok/post.md' => 'ok',
            '../evil.md' => 'x',
            'content/posts/../../evil2.md' => 'x',
            '/abs.md' => 'x',
            'app/Admin.php' => 'x',
            'content/posts/a/shell.php' => '<?php',
            'content/posts/a/.htaccess' => 'x',
            'content/posts/a/bild.phtml' => 'x',
            'content/other/post.md' => 'x',
        ]);

        $result = $this->backup()->restore($zip);

        $this->assertSame(['restored' => 1, 'skipped' => 8], $result);
        $this->assertFileDoesNotExist($this->dir . '/../evil.md');
        $this->assertFileDoesNotExist($this->dir . '/posts/a/shell.php');
        $this->assertFileExists($this->dir . '/posts/ok/post.md');
    }

    public function testRestoreTakesOnlyRealImagesAndNoHiddenPrograms(): void
    {
        ob_start();
        imagewebp(imagecreatetruecolor(2, 2));
        $image = (string) ob_get_clean();

        $result = $this->backup()->restore($this->zip([
            'content/posts/a/bild-800.webp' => $image,
            'content/posts/a/urlaub.2026.webp' => $image,
            'content/posts/a/shell.webp' => '<?php echo 1;',
            'content/posts/a/shell.php.webp' => $image,
            'content/posts/a/shell.PHTML.md' => 'x',
        ]));

        $this->assertSame(['restored' => 2, 'skipped' => 3], $result);
        $this->assertSame($image, file_get_contents($this->dir . '/posts/a/bild-800.webp'));
    }

    public function testSkippedFilesAreNotHeldInMemoryTwice(): void
    {
        $zip = $this->zip(['fremd/gross.png' => str_repeat('x', 20_000_000)]);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertSame(['restored' => 0, 'skipped' => 1], $this->backup()->restore($zip));
        $this->assertLessThan(30_000_000, memory_get_peak_usage() - $before);
    }

    public function testRestoreRejectsNonZipsAndTooLargeArchives(): void
    {
        file_put_contents($this->dir . '/kein.zip', 'kein zip');
        try {
            $this->backup()->restore($this->dir . '/kein.zip');
            $this->fail('kein ZIP muss abgelehnt werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ZIP', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->backup()->restore($this->zip(['content/posts/a/post.md' => str_repeat('x', 5000)]), maxBytes: 1000);
    }

    public function testAFailedBackupIsAnErrorAndNotAnEmptyZip(): void
    {
        chmod($this->dir . '/posts/a/post.md', 0o000);
        try {
            $this->backup()->create();
            $this->fail('unlesbare Datei muss auffallen');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Backup', $e->getMessage());
        } finally {
            chmod($this->dir . '/posts/a/post.md', 0o644);
        }
    }

    public function testTheBackupFileIsNotReadableForOthers(): void
    {
        $file = $this->backup()->create();
        $this->assertSame(0o600, fileperms($file) & 0o777);
        unlink($file);
    }

    public function testADamagedZipChangesNothing(): void
    {
        $file = $this->dir . '/in.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        foreach (['content/settings.json' => '{"neu":1}', 'content/posts/a/post.md' => 'NeuerInhalt'] as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setCompressionName($name, \ZipArchive::CM_STORE);
        }
        $zip->close();
        file_put_contents($file, str_replace('NeuerInhalt', 'NeuerXXhalt', (string) file_get_contents($file)));
        try {
            $this->backup()->restore($file);
            $this->fail('beschädigt');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('beschädigt', $e->getMessage());
        }
        $this->assertSame('Beitrag', file_get_contents($this->dir . '/posts/a/post.md'));
        $this->assertSame('{}', file_get_contents($this->dir . '/settings.json'));
    }

    public function testRestoreIgnoresFolderEntries(): void
    {
        $file = $this->zip(['content/posts/a/post.md' => 'Neu']);
        $zip = new \ZipArchive();
        $zip->open($file);
        $zip->addEmptyDir('content/posts/leer');
        $zip->close();

        $this->assertSame(['restored' => 1, 'skipped' => 0], $this->backup()->restore($file));
        $this->assertDirectoryDoesNotExist($this->dir . '/posts/leer');
    }
}
