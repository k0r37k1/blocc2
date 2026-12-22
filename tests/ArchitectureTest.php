<?php

declare(strict_types=1);

namespace Blocc\Tests;

use PHPUnit\Framework\TestCase;

/** Hält die MVC-Trennung fest: wer wen kennen darf. */
final class ArchitectureTest extends TestCase
{
    public function testLayersOnlyKnowWhatTheyMayKnow(): void
    {
        $forbidden = ['Models' => 'Controllers|Views', 'Views' => 'Controllers', 'Core' => 'Controllers|Views|Models'];
        $found = [];
        foreach ($forbidden as $layer => $others) {
            foreach (glob(__DIR__ . "/../app/$layer/*.php") ?: [] as $file) {
                preg_match_all('/Blocc\\\\(?:' . $others . ')\\\\\w+/', (string) file_get_contents($file), $m);
                foreach ($m[0] as $class) {
                    // Der Kernel ist der Eingang und ruft die beiden Haupt-Controller auf.
                    basename($file) === 'Kernel.php' && str_starts_with($class, 'Blocc\\Controllers') || $found[] = basename($file) . " kennt $class";
                }
            }
        }

        $this->assertSame([], $found);
    }

    public function testModelsAndControllersContainNoHtml(): void
    {
        foreach ([...glob(__DIR__ . '/../app/Models/*.php') ?: [], ...glob(__DIR__ . '/../app/Controllers/{,Admin/}*.php', GLOB_BRACE) ?: []] as $file) {
            $this->assertDoesNotMatchRegularExpression('#</(?:p|a|div|span|h[1-6]|ul|li|form)>#', (string) file_get_contents($file), basename($file));
        }
    }
}
