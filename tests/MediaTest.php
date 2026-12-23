<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Media;
use PHPUnit\Framework\TestCase;

final class MediaTest extends TestCase
{
    private string $dir;
    private string $src;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-media-' . bin2hex(random_bytes(4));
        $this->src = sys_get_temp_dir() . '/blocc2-src-' . bin2hex(random_bytes(4));
        mkdir($this->src);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, $this->src] as $d) {
            foreach (glob("$d/*") ?: [] as $f) {
                unlink($f);
            }
            is_dir($d) && rmdir($d);
        }
    }

    private function png(int $w, int $h, string $name = 'bild.png'): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 80, 40));
        $file = "$this->src/$name";
        imagepng($img, $file);

        return $file;
    }

    public function testStoresResizedWebpVariantsWithoutUpscaling(): void
    {
        $media = new Media($this->dir);
        $name = $media->store($this->png(2000, 1000), 'Mein Foto ÄÖ.PNG');

        $this->assertMatchesRegularExpression('/^mein-foto-aeoe-[0-9a-f]{8}$/', $name);
        foreach ([480, 960, 1600] as $w) {
            $this->assertFileExists("$this->dir/$name-$w.webp");
            $this->assertSame([$w, (int) round($w / 2)], array_slice(getimagesize("$this->dir/$name-$w.webp") ?: [], 0, 2));
        }
        $this->assertFileDoesNotExist("$this->dir/$name-2000.webp");
    }

    public function testVeryLongFileNamesAreShortened(): void
    {
        $name = new Media($this->dir)->store($this->png(300, 200), str_repeat('langer-name-', 20) . '.png');

        $this->assertFileExists("$this->dir/$name-300.webp");
        $this->assertLessThanOrEqual(100, strlen($name), 'so viel erlauben die Einstellungen für Logo und Avatar');
    }

    public function testSmallImageKeepsItsOwnWidthOnly(): void
    {
        $media = new Media($this->dir);
        $name = $media->store($this->png(300, 200), 'klein.png');

        $this->assertSame(["$name-300.webp"], array_map('basename', glob("$this->dir/$name-*.webp") ?: []));
        $info = $media->info($name);
        $this->assertSame(300, $info['width'] ?? null);
        $this->assertSame(200, $info['height'] ?? null);
        $this->assertSame("/uploads/$name-300.webp 300w", $info['srcset'] ?? null);
    }

    public function testInfoPicksThe960VariantAsSrcAndListsAllInSrcset(): void
    {
        $media = new Media($this->dir);
        $name = $media->store($this->png(2000, 1000), 'x.png');
        $info = $media->info($name);

        $this->assertSame("/uploads/$name-960.webp", $info['src'] ?? null);
        $this->assertSame("/uploads/$name-480.webp 480w, /uploads/$name-960.webp 960w, /uploads/$name-1600.webp 1600w", $info['srcset'] ?? null);
        $this->assertSame(960, $info['width'] ?? null);
        $this->assertSame(480, $info['height'] ?? null);
        $this->assertNull($media->info('gibt-es-nicht'));
        $this->assertNull($media->info('../etc/passwd'));
    }

    public function testRejectsNonImagesAndUnsupportedTypes(): void
    {
        $media = new Media($this->dir);
        file_put_contents("$this->src/text.png", 'kein bild');
        file_put_contents("$this->src/vektor.svg", '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>');

        foreach (['text.png', 'vektor.svg'] as $file) {
            try {
                $media->store("$this->src/$file", $file);
                $this->fail("$file wurde angenommen");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Bild', $e->getMessage());
            }
        }
        $this->assertSame([], $media->all());
    }

    public function testRejectsHugeImagesAndFiles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Media($this->dir, maxPixels: 1000)->store($this->png(100, 100), 'gross.png');
    }

    public function testRejectsFilesOverTheByteLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Media($this->dir, maxBytes: 10)->store($this->png(100, 100), 'schwer.png');
    }

    public function testAllListsNewestFirstWithWidths(): void
    {
        $media = new Media($this->dir);
        $a = $media->store($this->png(600, 300, 'a.png'), 'a.png');
        touch("$this->dir/$a-480.webp", time() - 100);
        touch("$this->dir/$a-600.webp", time() - 100);
        $b = $media->store($this->png(300, 300, 'b.png'), 'b.png');

        $all = $media->all();

        $this->assertSame([$b, $a], array_column($all, 'name'));
        $this->assertSame([480, 600], $all[1]['widths']);
        $this->assertTrue($media->exists($a));
        $this->assertFalse($media->exists('nope'));
    }


    public function testDeleteRemovesAllVariantsOfOneImageOnly(): void
    {
        $media = new Media($this->dir);
        $a = $media->store($this->png(2000, 1000, 'a.png'), 'a.png');
        $b = $media->store($this->png(600, 300, 'b.png'), 'b.png');

        $this->assertTrue($media->delete($a));

        $this->assertSame([], glob("$this->dir/$a-*.webp"));
        $this->assertTrue($media->exists($b));
        $this->assertFalse($media->delete($a));
        $this->assertFalse($media->delete('../x'));
        $this->assertFalse($media->delete(''));
    }

    public function testDeleteDoesNotMistakeAnImageWhoseNameStartsLikeAnother(): void
    {
        $media = new Media($this->dir);
        $file = $this->png(300, 200, 'x.png');
        copy($file, "$this->src/y.png");
        $short = $media->store($file, 'urlaub.png');
        $media->store("$this->src/y.png", 'urlaub-2.png');

        $media->delete($short);

        $this->assertCount(1, $media->all());
    }

    public function testRaisesTheMemoryLimitForLargeImages(): void
    {
        $before = (string) ini_get('memory_limit');
        $file = sys_get_temp_dir() . '/blocc2-mem-' . bin2hex(random_bytes(4)) . '.png';
        imagepng(imagecreatetruecolor(100, 100), $file);
        $dir = $file . '-uploads';
        ini_set('memory_limit', (string) (memory_get_usage(true) + 8_000_000));
        try {
            new Media($dir)->store($file, 'x.png');
            $this->assertSame('512M', ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $before);
            unlink($file);
            \Blocc\Core\Folder::remove($dir);
        }
    }

    public function testGalleryDescribesEveryImageLikeInfo(): void
    {
        $media = new Media($this->dir);
        $a = $media->store($this->png(1200, 600), 'a.png');
        $b = $media->store($this->png(300, 200), 'b.png');

        $gallery = array_column($media->gallery(), null, 'name');
        $this->assertCount(2, $gallery);
        foreach ([$a, $b] as $name) {
            $this->assertSame(['name' => $name] + ($media->info($name) ?? []), $gallery[$name]);
        }
    }

    public function testGifAndWebpAreAcceptedToo(): void
    {
        $media = new Media($this->dir);
        $img = imagecreatetruecolor(300, 200);
        imagegif($img, "$this->src/a.gif");
        imagewebp($img, "$this->src/a.webp");

        foreach (['a.gif', 'a.webp'] as $file) {
            $this->assertSame([300, 200], array_slice(array_values($media->info($media->store("$this->src/$file", $file)) ?? []), 2), $file);
        }
    }

    public function testATruncatedImageIsRejectedAndStoresNothing(): void
    {
        $file = $this->png(300, 200);
        file_put_contents($file, substr((string) file_get_contents($file), 0, 40)); // der Kopf mit den Maßen ist noch da
        try {
            new Media($this->dir)->store($file, 'kaputt.png');
            $this->fail('sollte abgelehnt werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nicht lesen', $e->getMessage());
        }
        $this->assertSame([], glob("$this->dir/*") ?: []);
    }

    public function testABrokenStoredFileHasNoInfo(): void
    {
        mkdir($this->dir);
        file_put_contents("$this->dir/kaputt-300.webp", 'kein bild');

        $this->assertNull(new Media($this->dir)->info('kaputt'));
    }

    /** @return iterable<string, array{int, int, int, string}> */
    public static function orientations(): iterable
    {
        // Das Foto ist links rot und rechts blau. Wo muss Rot nach dem Drehen liegen?
        yield 'normal' => [1, 400, 200, 'links'];
        yield 'auf dem Kopf' => [3, 400, 200, 'rechts'];
        yield 'nach rechts drehen' => [6, 200, 400, 'oben'];
        yield 'nach links drehen' => [8, 200, 400, 'unten'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('orientations')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('exif')]
    public function testPhonePhotosAreTurnedUpright(int $orientation, int $width, int $height, string $red): void
    {
        $img = imagecreatetruecolor(400, 200);
        imagefilledrectangle($img, 0, 0, 199, 199, 0xFF0000);
        imagefilledrectangle($img, 200, 0, 399, 199, 0x0000FF);
        imagejpeg($img, "$this->src/foto.jpg", 95);
        // Kleinster EXIF-Block: ein einziger Eintrag, 0x0112 = Orientation.
        $exif = "Exif\0\0MM\0*" . pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
        $jpeg = (string) file_get_contents("$this->src/foto.jpg");
        file_put_contents("$this->src/foto.jpg", substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        $media = new Media($this->dir);
        $name = $media->store("$this->src/foto.jpg", 'foto.jpg');
        $info = $media->info($name) ?? [];
        $this->assertSame([$width, $height], [$info['width'] ?? 0, $info['height'] ?? 0]);

        $out = imagecreatefromwebp("$this->dir/$name-$width.webp") ?: $this->fail('nicht lesbar');
        [$x, $y] = ['links' => [40, 100], 'rechts' => [360, 100], 'oben' => [100, 40], 'unten' => [100, 360]][$red];
        $this->assertGreaterThan(200, imagecolorat($out, $x, $y) >> 16 & 0xFF);
        $this->assertLessThan(60, imagecolorat($out, $width - $x, $height - $y) >> 16 & 0xFF);
    }
}
