<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use PHPUnit\Framework\TestCase;

final class FolderTest extends TestCase
{
    public function testRemovesALinkButNeverWhatItPointsTo(): void
    {
        $dir = sys_get_temp_dir() . '/blocc2-folder-' . bin2hex(random_bytes(4));
        mkdir("$dir/ziel", 0o755, true);
        mkdir("$dir/weg/unter", 0o755, true);
        file_put_contents("$dir/ziel/bleibt.txt", 'x');
        symlink("$dir/ziel", "$dir/link");
        symlink("$dir/ziel", "$dir/weg/unter/link");

        Folder::remove("$dir/link");
        Folder::remove("$dir/weg");
        Folder::remove("$dir/gibt-es-nicht");

        $this->assertFalse(is_link("$dir/link"));
        $this->assertDirectoryDoesNotExist("$dir/weg");
        $this->assertFileExists("$dir/ziel/bleibt.txt");

        Folder::remove("$dir/ziel/bleibt.txt");
        $this->assertFileDoesNotExist("$dir/ziel/bleibt.txt");
        Folder::remove($dir);
        $this->assertDirectoryDoesNotExist($dir);
    }
}
