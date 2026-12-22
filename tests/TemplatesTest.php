<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Views\Templates;
use PHPUnit\Framework\TestCase;

final class TemplatesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blocc2-tpl-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/theme', 0o777, true);
        file_put_contents($this->tmp . '/theme/t.latte', 'Hallo {$name}');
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
        $rm($this->tmp);
    }

    public function testCreatesMissingNestedCacheDirectory(): void
    {
        $cache = $this->tmp . '/storage/cache/latte';
        $engine = Templates::engine($this->tmp . '/theme', $cache, autoRefresh: false);

        $this->assertSame('Hallo Welt', $engine->renderToString('t.latte', ['name' => 'Welt']));
        $this->assertDirectoryExists($cache);
    }

    public function testEscapesHtmlByDefault(): void
    {
        $engine = Templates::engine($this->tmp . '/theme', $this->tmp . '/c', autoRefresh: true);

        $this->assertSame('Hallo &lt;b&gt;', $engine->renderToString('t.latte', ['name' => '<b>']));
    }

    public function testACacheFolderThatCannotBeCreatedIsNamed(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'blocc2-cache');
        try {
            @Templates::engine(__DIR__, "$file/latte", autoRefresh: true);
            $this->fail('sollte scheitern');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("$file/latte", $e->getMessage());
        } finally {
            unlink($file);
        }
    }
}
