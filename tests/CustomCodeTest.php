<?php declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\CustomCode;
use PHPUnit\Framework\TestCase;

final class CustomCodeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-code-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        \Blocc\Core\Folder::remove($this->dir);
    }

    public function testNothingIsStoredAtFirst(): void
    {
        $code = new CustomCode($this->dir);

        self::assertSame('', $code->get('css'));
        self::assertSame('', $code->get('js'));
        self::assertSame(['css' => null, 'js' => null], $code->urls());
    }

    public function testSavedCodeIsReadBackAndGetsAVersionedUrl(): void
    {
        $code = new CustomCode($this->dir);

        self::assertSame([], $code->save('css', "a { color: red; }\n"));
        self::assertSame([], $code->save('js', "console.log('hi');\n"));

        self::assertSame("a { color: red; }\n", $code->get('css'));
        self::assertMatchesRegularExpression('#^/assets/eigen\.css\?v=[0-9a-f]{8}$#', (string) $code->urls()['css']);
        self::assertMatchesRegularExpression('#^/assets/eigen\.js\?v=[0-9a-f]{8}$#', (string) $code->urls()['js']);
        self::assertFileExists($this->dir . '/eigen.css');
    }

    public function testTheVersionChangesWhenTheCodeChanges(): void
    {
        $code = new CustomCode($this->dir);
        $code->save('css', 'a{color:red}');
        $first = $code->urls()['css'];

        $code->save('css', 'a{color:blue}');

        self::assertNotSame($first, $code->urls()['css']);
    }

    public function testSavingEmptyCodeRemovesTheFileSoThePageStopsLoadingIt(): void
    {
        $code = new CustomCode($this->dir);
        $code->save('css', 'a{color:red}');

        $code->save('css', "  \n\t");

        self::assertFileDoesNotExist($this->dir . '/eigen.css');
        self::assertNull($code->urls()['css']);
        self::assertSame([], $code->save('css', ''), 'leeres Speichern ohne Datei ist kein Fehler');
    }

    public function testLineEndingsAreNormalised(): void
    {
        $code = new CustomCode($this->dir);

        $code->save('css', "a{}\r\nb{}\r\n");

        self::assertSame("a{}\nb{}\n", $code->get('css'));
    }

    public function testUnknownKindAndOversizedCodeAreRejectedWithoutWriting(): void
    {
        $code = new CustomCode($this->dir);

        self::assertNotSame([], $code->save('php', '<?php'));
        self::assertNotSame([], $code->save('css', str_repeat('a', 100_001)));
        self::assertDirectoryDoesNotExist($this->dir);
        self::assertSame('', $code->get('php'));
        self::assertNull($code->urls()['css']);
    }

    public function testInvalidUtf8IsRejected(): void
    {
        self::assertNotSame([], (new CustomCode($this->dir))->save('css', "a{content:'\xff'}"));
    }
}
