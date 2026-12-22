<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Views\Templates;
use PHPUnit\Framework\TestCase;

final class IconsTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blocc-icons-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/t', 0o777, true);
    }

    protected function tearDown(): void
    {
        \Blocc\Core\Folder::remove($this->tmp);
    }

    public function testIconFunctionRendersADecorativeSpriteReference(): void
    {
        file_put_contents($this->tmp . '/t/i.latte', "{icon('save')}|{icon('trash-2', 'size-4 text-red-700')}");

        $html = Templates::engine($this->tmp . '/t', $this->tmp . '/c', autoRefresh: true)->renderToString('i.latte');

        $this->assertMatchesRegularExpression('~<svg class="icon size-5" aria-hidden="true" focusable="false"><use href="/assets/icons\.svg\?v=[0-9a-f]{8}#save"></use></svg>~', $html);
        $this->assertStringContainsString('class="icon size-4 text-red-700"', $html);
        $this->assertStringContainsString('#trash-2"', $html);
    }

    public function testIconNamesAreRestrictedToSafeCharacters(): void
    {
        file_put_contents($this->tmp . '/t/i.latte', "{icon('x\"><script>')}");

        $this->expectException(\InvalidArgumentException::class);
        Templates::engine($this->tmp . '/t', $this->tmp . '/c', autoRefresh: true)->renderToString('i.latte');
    }

    public function testEveryIconUsedInTemplatesExistsInTheSprite(): void
    {
        $sprite = (string) file_get_contents(__DIR__ . '/../public/assets/icons.svg');
        $used = [];
        foreach (array_merge(glob(__DIR__ . '/../themes/classic/*.latte') ?: [], glob(__DIR__ . '/../app/Views/admin/*.latte') ?: [], glob(__DIR__ . '/../modules/*/*.latte') ?: []) as $file) {
            preg_match_all("/icon\\('([a-z0-9-]+)'/", (string) file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                $used[$name][] = basename($file);
            }
        }

        $this->assertNotEmpty($used, 'Templates nutzen Icons');
        foreach ($used as $name => $files) {
            $this->assertStringContainsString('id="' . $name . '"', $sprite, "Icon $name (in " . implode(', ', $files) . ') fehlt in icons.svg');
        }
    }

    public function testEveryProfileLinkHasLabelExampleAndAnIconInTheSprite(): void
    {
        $sprite = (string) file_get_contents(__DIR__ . '/../public/assets/icons.svg');

        $this->assertSame(\Blocc\Models\Settings::LINKS, array_keys(\Blocc\Models\Settings::NETWORKS));
        foreach (\Blocc\Models\Settings::NETWORKS as $key => [$label, $icon, $example]) {
            $this->assertNotSame('', $label . $example, $key);
            $this->assertStringContainsString('id="' . $icon . '"', $sprite, "Icon $icon ($key) fehlt in icons.svg");
        }
    }
}
