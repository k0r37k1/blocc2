<?php

declare(strict_types=1);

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

        $this->assertSame(['eins' => null, 'zwei' => null], $modules->all());
        $this->assertSame('EZ', $hooks->apply('footer', ''));
    }

    public function testFoldersStartingWithUnderscoreAreTemplatesAndIgnored(): void
    {
        $this->module('_vorlage', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('head', fn (string \$html) => 'X'); };");
        $hooks = new Hooks();

        new Modules($this->dir)->load($hooks);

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

        $this->assertSame(['a-syntax', 'b-wirft', 'c-falsch', 'd-gut'], array_keys($modules->all()));
        $this->assertSame(['d-gut'], array_keys($modules->all(), null, true));
        $this->assertSame('kaputt', $modules->all()['b-wirft']);
        $this->assertSame('ok', $hooks->apply('head', ''));
    }

    public function testTheOverviewShowsInactiveModulesButNotTheTemplate(): void
    {
        $this->module('an', '<?php return fn () => null;');
        $this->module('_aus', "<?php throw new \\RuntimeException('wird nie ausgeführt');");
        $this->module('_beispiel', '<?php return fn () => null;');
        $this->module('kaputt', '<?php return 42;');
        $modules = new Modules($this->dir);
        $modules->load(new Hooks());

        $this->assertSame(['an' => 'active', 'aus' => 'inactive', 'kaputt' => 'error'], array_map(fn(array $m): string => $m['state'], $modules->overview()));
        $this->assertStringContainsString('Funktion zurückgeben', $modules->overview()['kaputt']['note']);
    }

    public function testAFailureWhileRunningIsRememberedUntilTheModuleChanges(): void
    {
        $this->module('stolpert', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('footer', fn (string \$html) => throw new \\RuntimeException('boom')); };");
        $this->module('gut', "<?php return function (\\Blocc\\Core\\Hooks \$h): void { \$h->on('footer', fn (string \$html) => \$html . 'G'); };");
        $file = $this->dir . '/module.json';
        $load = function (int $now) use ($file): array {
            clearstatcache();
            $modules = new Modules($this->dir, $file, fn(): int => $now, fn(string $m) => null);
            $hooks = new Hooks($modules->report(...));
            $modules->load($hooks);

            return [$modules, $hooks];
        };
        [$modules, $hooks] = $load(1000);
        $this->assertSame('G', $hooks->apply('footer', ''));

        [$modules] = $load(2000); // die nächste Anfrage
        $this->assertSame('failed', $modules->overview()['stolpert']['state']);
        $this->assertStringContainsString('boom', $modules->overview()['stolpert']['note']);
        $this->assertSame(1000, $modules->overview()['stolpert']['time']);
        $this->assertSame('active', $modules->overview()['gut']['state']);
        $this->assertSame('active', $load(1000 + 8 * 86400)[0]->overview()['stolpert']['state'], 'nach einer Woche ohne neuen Fehler erledigt');

        touch("$this->dir/stolpert/module.php", 1_000_000_000);
        $this->assertSame('active', $load(2000)[0]->overview()['stolpert']['state'], 'eine neue Fassung fängt sauber an');
        unlink($file);
    }

    public function testMissingFolderMeansNoModules(): void
    {
        $modules = new Modules($this->dir . '/gibt-es-nicht');
        $modules->load(new Hooks());

        $this->assertSame([], $modules->all());
    }

    public function testTheVersionChangesWhenAModuleIsAddedChangedOrRemoved(): void
    {
        $version = function (): string {
            clearstatcache();
            $modules = new Modules($this->dir);
            $modules->load(new Hooks());

            return $modules->version();
        };
        $none = $version();
        $this->module('_vorlage', '<?php return fn () => null;');
        $this->assertSame($none, $version(), 'Vorlagen zählen nicht');
        $this->module('eins', '<?php return fn () => null;');
        $added = $version();
        $this->assertSame($added, $version());
        touch("$this->dir/eins/module.php", 1_000_000_000);
        $changed = $version();

        $this->assertCount(3, array_unique([$none, $added, $changed]));
        rename("$this->dir/eins", "$this->dir/_eins");
        $this->assertSame($none, $version());
    }

    public function testTheExampleInTheManualAndTheTemplateWork(): void
    {
        $root = dirname(__DIR__);
        preg_match('/```php\n(.+?)```/s', (string) file_get_contents("$root/modules/README.md"), $example);
        $this->module('danke', $example[1]);
        $this->module('vorlage', (string) file_get_contents("$root/modules/_beispiel/module.php"));
        $hooks = new Hooks();
        $modules = new Modules($this->dir);

        $modules->load($hooks);

        $this->assertSame(['danke' => null, 'vorlage' => null], $modules->all());
        $this->assertSame('<p class="danke">Danke fürs Lesen!</p>', $hooks->apply('post_after', '', 'start'));
        $this->assertSame("Hallo\n", $hooks->respond('/beispiel.txt')?->body);
        $this->assertSame(['beispiel'], array_keys($hooks->pages()));
    }
}
