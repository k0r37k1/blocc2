<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Models\Update;
use PHPUnit\Framework\TestCase;

final class UpdateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/blocc2-update-' . bin2hex(random_bytes(4));
        $this->put([
            'version.json' => '{"version":"2.0.0","php":"8.5.0"}',
            'app/Core/Kernel.php' => 'alt', 'app/Weg.php' => 'alt', 'app/Views/admin/a.latte' => 'alt', 'vendor/autoload.php' => 'alt', 'themes/classic/home.latte' => 'alt',
            'themes/meins/home.latte' => 'meins', 'modules/meins/module.php' => 'meins', 'public/index.php' => 'alt', 'public/assets/ui.js' => 'alt',
            'public/assets/eigen.css' => 'meins', 'public/uploads/bild.webp' => 'meins', 'content/posts/a/post.md' => 'meins',
            'config/local.php' => 'meins', 'storage/auth/admin.json' => 'meins', 'storage/cache/latte/x.php' => 'alt',
        ]);
    }

    protected function tearDown(): void
    {
        chmod($this->root . '/public/assets', 0o755);
        Folder::remove($this->root);
    }

    /** @param array<string, string> $files */
    private function put(array $files): void
    {
        foreach ($files as $name => $content) {
            is_dir(dirname("$this->root/$name")) || mkdir(dirname("$this->root/$name"), 0o755, true);
            file_put_contents("$this->root/$name", $content);
        }
    }

    private function update(): Update
    {
        return new Update($this->root, TestKey::public());
    }

    private function read(string $name): string
    {
        return (string) file_get_contents("$this->root/$name");
    }

    /** @param array<string, ?string> $changes null = Datei weglassen */
    private function zip(array $changes = []): string
    {
        $files = array_filter($changes + [
            'version.json' => '{"version":"2.1.0","php":"8.5.0"}', 'app/Core/Kernel.php' => 'neu', 'app/Views/admin/a.latte' => 'neu', 'vendor/autoload.php' => 'neu',
            'themes/classic/home.latte' => 'neu', 'public/index.php' => 'neu', 'public/assets/ui.js' => 'neu',
        ], is_string(...));
        $files += ['signature.txt' => TestKey::sign($files)];
        $zip = new \ZipArchive();
        $zip->open("$this->root/update.zip", \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return "$this->root/update.zip";
    }

    public function testReplacesTheProgramAndKeepsEverythingPersonal(): void
    {
        $update = $this->update();
        $this->assertSame('2.0.0', $update->version());
        $this->assertSame('2.1.0', $update->apply($this->zip()));

        $this->assertSame('2.1.0', $update->version());
        foreach (['app/Core/Kernel.php', 'app/Views/admin/a.latte', 'vendor/autoload.php', 'themes/classic/home.latte', 'public/index.php', 'public/assets/ui.js'] as $file) {
            $this->assertSame('neu', $this->read($file), $file);
        }
        $this->assertFileDoesNotExist("$this->root/app/Weg.php", 'entfallene Programmdateien verschwinden');
        $this->assertDirectoryDoesNotExist("$this->root/storage/cache");
        foreach (['themes/meins/home.latte', 'modules/meins/module.php', 'public/assets/eigen.css', 'public/uploads/bild.webp', 'content/posts/a/post.md', 'config/local.php', 'storage/auth/admin.json'] as $file) {
            $this->assertSame('meins', $this->read($file), $file);
        }
        $this->assertSame('alt', $this->read('storage/update/old/app/Core/Kernel.php'), 'der alte Stand bleibt zum Zurückholen');
    }

    /** @return iterable<string, array{array<string, ?string>}> */
    public static function badPackages(): iterable
    {
        yield 'Inhalte' => [['content/posts/a/post.md' => 'neu']];
        yield 'Zugang' => [['storage/auth/admin.json' => 'neu']];
        yield 'eigene Einstellungen' => [['config/local.php' => 'neu']];
        yield 'eigenes CSS' => [['public/assets/eigen.css' => 'neu']];
        yield 'fremdes PHP' => [['public/shell.php' => 'neu']];
        yield 'PHP bei den Bildern' => [['public/uploads/x.php' => 'neu']];
        yield 'Pfad nach oben' => [['app/../../x.php' => 'neu']];
        yield 'unvollständig' => [['vendor/autoload.php' => null]];
        yield 'ohne Version' => [['version.json' => null]];
        yield 'unlesbare Version' => [['version.json' => 'kein JSON']];
        yield 'älter' => [['version.json' => '{"version":"1.9.0","php":"8.5.0"}']];
        yield 'PHP zu alt' => [['version.json' => '{"version":"2.1.0","php":"99.0"}']];
    }

    /** @param array<string, ?string> $changes */
    #[\PHPUnit\Framework\Attributes\DataProvider('badPackages')]
    public function testRejectsPackagesThatAreNoCompleteUpdateAndChangesNothing(array $changes): void
    {
        try {
            $this->update()->apply($this->zip($changes));
            $this->fail('sollte abgelehnt werden');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame('alt', $this->read('app/Core/Kernel.php'));
        $this->assertSame('meins', $this->read('content/posts/a/post.md'));
        $this->assertSame('2.0.0', $this->update()->version());
    }

    public function testRollsBackWhenAFileCannotBeReplaced(): void
    {
        // „config“ ist hier eine Datei: Die Rechte stimmen, trotzdem scheitert der Tausch beim letzten Schritt.
        Folder::remove($this->root . '/config');
        $this->put(['config' => 'kein Ordner']);
        try {
            $this->update()->apply($this->zip(['config/site.php' => 'neu']));
            $this->fail('sollte scheitern');
        } catch (\RuntimeException) {
        }
        foreach (['app/Core/Kernel.php', 'app/Weg.php', 'app/Views/admin/a.latte', 'vendor/autoload.php', 'themes/classic/home.latte', 'public/index.php', 'public/assets/ui.js'] as $file) {
            $this->assertSame('alt', $this->read($file), $file);
        }
        $this->assertSame('2.0.0', $this->update()->version());
    }

    public function testTheDevelopmentFolderIsProtected(): void
    {
        $this->assertFalse($this->update()->isDevelopment());
        mkdir($this->root . '/tests');
        $this->assertTrue($this->update()->isDevelopment());
        $this->expectException(\InvalidArgumentException::class);
        $this->update()->apply($this->zip());
    }

    public function testCheckOnlyLooksAtThePackageEvenInTheDevelopmentFolder(): void
    {
        mkdir($this->root . '/tests');
        $this->assertSame('2.1.0', $this->update()->check($this->zip()));
        $this->assertSame('alt', $this->read('app/Core/Kernel.php'));
        $this->assertDirectoryDoesNotExist($this->root . '/storage/update');

        $this->expectException(\InvalidArgumentException::class);
        $this->update()->check($this->zip(['content/x.md' => 'fremd']));
    }

    /** @return iterable<string, array{array<string, ?string>, string}> */
    public static function forgedPackages(): iterable
    {
        yield 'ohne Signatur' => [['signature.txt' => ''], 'nicht echt'];
        yield 'Unsinn als Signatur' => [['signature.txt' => 'abc'], 'nicht echt'];
        yield 'fremde Signatur' => [['signature.txt' => TestKey::sign(['app/Core/Kernel.php' => 'anders'])], 'nicht echt'];
        yield 'unterschriebener Pfad nach draußen' => [['signature.txt' => TestKey::sign(['content/posts/a/post.md' => 'x'])], 'nicht echt'];
    }

    /** @param array<string, ?string> $changes */
    #[\PHPUnit\Framework\Attributes\DataProvider('forgedPackages')]
    public function testRejectsForgedPackages(array $changes, string $message): void
    {
        try {
            $this->update()->apply($this->zip($changes));
            $this->fail('sollte abgelehnt werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame('alt', $this->read('app/Core/Kernel.php'));
    }

    public function testRejectsAFileThatWasChangedOrAddedAfterSigning(): void
    {
        foreach (['app/Core/Kernel.php', 'app/Dazu.php'] as $name) {
            $file = $this->zip();
            $zip = new \ZipArchive();
            $zip->open($file);
            $zip->addFromString($name, 'böse');
            $zip->close();
            try {
                $this->update()->check($file);
                $this->fail('sollte abgelehnt werden');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('nicht echt', $e->getMessage());
            }
        }
    }

    public function testNamesFoldersWithoutWritePermissionBeforeTouchingAnything(): void
    {
        $this->assertSame([], $this->update()->unwritable());
        chmod($this->root . '/public/assets', 0o555);
        $this->assertSame(['public/assets'], $this->update()->unwritable());
        try {
            $this->update()->apply($this->zip());
            $this->fail('sollte abgelehnt werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('public/assets', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($this->root . '/storage/update');
    }

    public function testOnlyOneUpdateRunsAtATime(): void
    {
        $lock = fopen($this->root . '/storage/update.lock', 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            $this->update()->apply($this->zip());
            $this->fail('sollte abgelehnt werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('läuft gerade', $e->getMessage());
        } finally {
            fclose($lock);
        }
        $this->assertSame('alt', $this->read('app/Core/Kernel.php'));
    }

    /**
     * Paket wie von bin/pack-update: nur geänderte Dateien, aber die unterschriebene Liste nennt den ganzen Zielstand.
     *
     * @param array<string, string> $unchanged Dateien, die laut Liste schon im Blog liegen müssen
     */
    private function delta(array $unchanged = []): string
    {
        $changed = ['version.json' => '{"version":"2.0.1","php":"8.5.0"}', 'app/Core/Kernel.php' => 'neu', 'app/Neu.php' => 'neu'];
        $target = $changed + $unchanged + ['app/Views/admin/a.latte' => 'alt', 'vendor/autoload.php' => 'alt', 'themes/classic/home.latte' => 'alt', 'public/index.php' => 'alt', 'public/assets/ui.js' => 'alt'];
        $zip = new \ZipArchive();
        $zip->open("$this->root/delta.zip", \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($changed + ['signature.txt' => TestKey::sign($target)] as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return "$this->root/delta.zip";
    }

    public function testAPackageWithOnlyTheChangedFilesKeepsTheRest(): void
    {
        $this->assertSame('2.0.1', $this->update()->apply($this->delta()));

        $this->assertSame('neu', $this->read('app/Core/Kernel.php'));
        $this->assertSame('neu', $this->read('app/Neu.php'));
        foreach (['app/Views/admin/a.latte', 'vendor/autoload.php', 'themes/classic/home.latte', 'public/index.php', 'public/assets/ui.js'] as $file) {
            $this->assertSame('alt', $this->read($file), $file);
        }
        $this->assertFileDoesNotExist("$this->root/app/Weg.php", 'steht nicht in der Liste, also entfallen');
        $this->assertSame('meins', $this->read('public/assets/eigen.css'));
        $this->assertSame('alt', $this->read('storage/update/old/app/Weg.php'));
    }

    public function testRejectsAChangedFilesPackageThatDoesNotFitTheInstalledVersion(): void
    {
        foreach ([['public/assets/ui.js' => 'aus 2.0.0.5'], ['app/Fehlt.php' => 'aus 2.0.0.5']] as $unchanged) {
            try {
                $this->update()->apply($this->delta($unchanged));
                $this->fail('sollte abgelehnt werden');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(array_key_first($unchanged), $e->getMessage());
                $this->assertStringContainsString('der Reihe nach', $e->getMessage());
            }
            $this->assertSame('alt', $this->read('app/Core/Kernel.php'));
            $this->assertFileExists("$this->root/app/Weg.php");
        }
    }

    public function testMissingReadmeFilesDoNotBlockAnUpdate(): void
    {
        $this->assertSame('2.0.1', $this->update()->apply($this->delta(['LIESMICH.txt' => 'x', 'LICENSE' => 'x', 'composer.json' => 'x', 'composer.lock' => 'x', 'config/local.php.example' => 'x'])));
    }

    public function testTheDevelopmentFolderChecksAPackageWithoutComparingItsOwnFiles(): void
    {
        mkdir($this->root . '/tests');
        $this->assertSame('2.0.1', $this->update()->check($this->delta(['app/Fehlt.php' => 'x'])));
    }

    public function testFolderEntriesInThePackageAreIgnored(): void
    {
        $file = $this->zip();
        $zip = new \ZipArchive();
        $zip->open($file);
        $zip->addEmptyDir('app');
        $zip->close();

        $this->assertSame('2.1.0', $this->update()->check($file));
    }
}
