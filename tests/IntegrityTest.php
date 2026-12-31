<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Models\Integrity;
use PHPUnit\Framework\TestCase;

final class IntegrityTest extends TestCase
{
    private string $root;
    private const PROGRAM = ['app/A.php' => "eins\nzwei\ndrei\n", 'app/B.php' => 'b', 'vendor/autoload.php' => 'v', 'themes/classic/home.latte' => 'h', 'public/index.php' => 'i'];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/blocc2-integrity-' . bin2hex(random_bytes(4));
        $this->put(self::PROGRAM);
        $this->put(['app/dateien.txt' => TestKey::sign(self::PROGRAM), 'config/local.php' => 'meins', 'modules/x/module.php' => 'm', '.htaccess' => 'h', 'public/uploads/a.webp' => 'bild']);
    }

    protected function tearDown(): void
    {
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

    private function integrity(): Integrity
    {
        return new Integrity($this->root, TestKey::public());
    }

    /** @return array<string, string> */
    private function findings(): array
    {
        return array_column($this->integrity()->check(), 'status', 'path');
    }

    public function testAnUntouchedBlogHasNoFindings(): void
    {
        $this->put(['storage/cache/latte/x.php' => 'x', 'storage/update/old/app/A.php' => 'x', 'app/.DS_Store' => 'x']);
        $this->assertSame([], $this->findings());
        $this->assertSame([], $this->findings(), 'auch beim zweiten Mal');
    }

    public function testChangedMissingAndForeignProgramFilesAreFound(): void
    {
        $this->findings();
        $this->put(['app/A.php' => 'boese', 'vendor/neu.php' => 'x']);
        unlink($this->root . '/app/B.php');
        $this->assertEquals(['app/A.php' => 'changed', 'app/B.php' => 'missing', 'vendor/neu.php' => 'foreign'], $this->findings());
    }

    public function testExecutableFilesWhereNoneBelongAreFoundEvenOnTheFirstRun(): void
    {
        $this->put(['public/uploads/shell.php' => 'x', 'public/uploads/b.PHP.webp' => 'x', 'public/uploads/c.pht' => 'x', 'public/uploads/x/.htaccess' => 'x', 'public/shell.php' => 'x', 'content/posts/a/s.phtml' => 'x',
            'storage/auth/s.php' => 'x', 'wp.php' => 'x', 'content/posts/a/post.md' => 'x', 'public/google123.html' => 'x']);
        $found = $this->findings();
        ksort($found);
        $this->assertSame(['content/posts/a/s.phtml', 'public/shell.php', 'public/uploads/b.PHP.webp', 'public/uploads/c.pht', 'public/uploads/shell.php', 'public/uploads/x/.htaccess', 'storage/auth/s.php', 'wp.php'], array_keys($found));
        $this->assertSame(['foreign'], array_values(array_unique($found)));
    }

    public function testOwnFilesAreComparedWithTheFirstRun(): void
    {
        $this->findings();
        $this->put(['config/local.php' => 'boese', 'modules/x/neu.php' => 'x', 'public/.user.ini' => 'auto_prepend_file=x']);
        unlink($this->root . '/.htaccess');
        $found = $this->integrity()->check();
        $this->assertEquals(['config/local.php' => 'changed', 'modules/x/neu.php' => 'foreign', 'public/.user.ini' => 'foreign', '.htaccess' => 'missing'], array_column($found, 'status', 'path'));

        $this->integrity()->confirm(array_column($found, 'id'));
        $this->assertSame([], $this->findings());
        $this->put(['config/local.php' => 'noch boeser']);
        $this->assertSame(['config/local.php' => 'changed'], $this->findings(), 'bestätigt gilt nur für genau diesen Stand');
    }

    public function testAForgedListIsAFindingItself(): void
    {
        $this->put(['app/A.php' => 'boese']);
        $this->put(['app/dateien.txt' => str_replace(hash('sha256', self::PROGRAM['app/A.php']), hash('sha256', 'boese'), (string) file_get_contents($this->root . '/app/dateien.txt'))]);
        $this->assertSame(['app/dateien.txt' => 'changed'], $this->findings());
        $this->integrity()->confirm(array_column($this->integrity()->check(), 'id'));
        $this->assertSame(['app/dateien.txt' => 'changed'], $this->findings(), 'sonst wäre die Prüfung des Programms mit einem Klick stumm');
    }

    public function testDiffAndRestoreUseTheVerifiedOriginal(): void
    {
        $this->findings(); // sauberer Stand: legt die Originale beiseite
        $this->put(['app/A.php' => "eins\nboese\ndrei\n"]);
        unlink($this->root . '/app/B.php');
        $ids = array_column($this->integrity()->check(), 'id', 'path');

        $this->assertSame([['=', 'eins'], ['-', 'zwei'], ['+', 'boese'], ['=', 'drei']], $this->integrity()->diff('app/A.php'));
        $this->put(['storage/cache/latte/alt.php' => 'vom veränderten Stand']);
        $this->integrity()->restore($ids['app/A.php']);
        $this->assertFileDoesNotExist($this->root . '/storage/cache/latte/alt.php');
        $this->integrity()->restore($ids['app/B.php']);
        $this->assertSame([], $this->findings());
        $this->assertSame(self::PROGRAM['app/A.php'], file_get_contents($this->root . '/app/A.php'));
    }

    public function testAManipulatedOriginalIsNeverRestored(): void
    {
        $this->findings();
        $this->put(['app/A.php' => 'boese']);
        $zip = new \ZipArchive();
        $zip->open($this->root . '/storage/security/original.zip');
        $zip->addFromString('app/A.php', 'auch boese');
        $zip->close();
        $id = $this->integrity()->check()[0]['id'];

        $this->expectException(\InvalidArgumentException::class);
        $this->integrity()->restore($id);
    }

    public function testForeignFilesAreMovedAwayAndCannotRunAnymore(): void
    {
        $this->put(['public/uploads/shell.php' => 'x']);
        $finding = $this->integrity()->check()[0];
        $this->integrity()->quarantine($finding['id']);

        $this->assertFileDoesNotExist($this->root . '/public/uploads/shell.php');
        $this->assertSame([], $this->findings());
        $kept = glob($this->root . '/storage/security/quarantine/*') ?: [];
        $this->assertCount(1, $kept);
        $this->assertStringEndsWith('.txt', $kept[0]);
    }

    public function testActionsOnlyWorkForCurrentFindings(): void
    {
        $this->findings();
        $this->expectException(\InvalidArgumentException::class);
        $this->integrity()->quarantine('../../config/local.php');
    }

    public function testChangesMadeInTheDashboardAreAccepted(): void
    {
        $this->findings();
        $this->put(['public/assets/eigen.js' => 'neu', 'config/local.php' => 'boese']);
        $this->integrity()->trust(['public/assets/eigen.js', 'public/assets/eigen.css']);
        $this->assertSame(['config/local.php' => 'changed'], $this->findings());
    }

    public function testTheDevelopmentFolderIsNotChecked(): void
    {
        $this->put(['tests/x.php' => 'x', 'app/A.php' => 'neu']);
        $this->assertSame([], $this->findings());
    }
}
