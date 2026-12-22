<?php declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Hooks;
use Blocc\Core\Modules;
use PHPUnit\Framework\TestCase;

final class ModulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-modules-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/module.php') ?: [] as $f) {
            unlink($f);
            rmdir(dirname($f));
        }
        rmdir($this->dir);
    }

    private function module(string $name, string $code): void
    {
        mkdir("$this->dir/$name");
        file_put_contents("$this->dir/$name/module.php", $code);
    }

    public function testLoadsEveryModuleAndLetsItRegisterHooks(): void
    {
        $this->module('eins', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('footer', fn (string \$html) => \$html . 'E'); };");
        $this->module('zwei', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('footer', fn (string \$html) => \$html . 'Z'); };");
        $hooks = new Hooks();
        $modules = new Modules($this->dir);

        $modules->load($hooks);

        $this->assertSame(['eins', 'zwei'], $modules->loaded());
        $this->assertSame('EZ', $hooks->apply('footer', ''));
        $this->assertSame([], $modules->errors());
    }

    public function testFoldersStartingWithUnderscoreAreTemplatesAndIgnored(): void
    {
        $this->module('_vorlage', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('head', fn (string \$html) => 'X'); };");
        $hooks = new Hooks();

        (new Modules($this->dir))->load($hooks);

        $this->assertSame('', $hooks->apply('head', ''));
    }

    public function testBrokenModulesAreSkippedAndReportedWhileOthersStillLoad(): void
    {
        $this->module('a-syntax', '<?php this is not php');
        $this->module('b-wirft', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { throw new \\RuntimeException('kaputt'); };");
        $this->module('c-falsch', '<?php return 42;');
        $this->module('d-gut', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('head', fn (string \$html) => 'ok'); };");
        $hooks = new Hooks();
        $modules = new Modules($this->dir);

        $modules->load($hooks);

        $this->assertSame(['d-gut'], $modules->loaded());
        $this->assertCount(3, $modules->errors());
        $this->assertSame('ok', $hooks->apply('head', ''));
    }

    public function testMissingFolderMeansNoModules(): void
    {
        $modules = new Modules($this->dir . '/gibt-es-nicht');
        $modules->load(new Hooks());

        $this->assertSame([], $modules->loaded());
    }
}
