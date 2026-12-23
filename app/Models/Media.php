<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\Slug;
use Blocc\Core\Upload;

/**
 * Bilder-Ablage in public/uploads: jedes hochgeladene Bild wird mit GD neu kodiert (entfernt EXIF und eingebettete Nutzlasten),
 * auf mehrere Breiten verkleinert (nie hochskaliert) und als WebP abgelegt. Dateiname: <name>-<breite>.webp.
 */
final class Media
{
    private const WIDTHS = [480, 960, 1600];
    private const SRC_WIDTH = 960;
    private const URL = '/uploads';

    public function __construct(
        private readonly string $dir,
        private readonly int $maxBytes = 10_000_000,
        private readonly int $maxPixels = 40_000_000,
    ) {}

    /** @return string Basisname ohne Breite und Endung */
    public function store(string $tmpFile, string $originalName): string
    {
        if ($tmpFile === '') {
            throw new \InvalidArgumentException(Upload::failed());
        }
        if (!is_file($tmpFile) || (int) filesize($tmpFile) > $this->maxBytes) {
            throw new \InvalidArgumentException(sprintf('Das Bild ist zu groß (höchstens %d MB).', intdiv($this->maxBytes, 1_000_000)));
        }
        $info = @getimagesize($tmpFile);
        $type = $info === false ? 0 : $info[2];
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new \InvalidArgumentException('Das ist kein unterstütztes Bild (JPEG, PNG, GIF oder WebP).');
        }
        if ($info[0] * $info[1] > $this->maxPixels) {
            throw new \InvalidArgumentException('Das Bild hat zu viele Pixel. Bitte vorher verkleinern.');
        }

        self::reserveMemory($info[0] * $info[1] * 4 * ($type === IMAGETYPE_JPEG ? 2 : 1) + 16_000_000); // 4 Bytes je Pixel, bei JPEG eine Kopie zum Drehen

        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($tmpFile),
            IMAGETYPE_PNG => @imagecreatefrompng($tmpFile),
            IMAGETYPE_GIF => @imagecreatefromgif($tmpFile), // nur das erste Einzelbild
            default => @imagecreatefromwebp($tmpFile),
        };
        if ($source === false) {
            throw new \InvalidArgumentException('Das Bild lässt sich nicht lesen.');
        }
        if ($type === IMAGETYPE_JPEG) {
            $source = $this->rotated($source, $tmpFile);
        }

        $base = (Slug::short(pathinfo($originalName, PATHINFO_FILENAME)) ?: 'bild') . '-' . bin2hex(random_bytes(4));
        $sourceWidth = imagesx($source);
        $widths = array_values(array_unique([...array_filter(self::WIDTHS, fn(int $w) => $w < $sourceWidth), min($sourceWidth, max(self::WIDTHS))]));
        is_dir($this->dir) || mkdir($this->dir, 0o755, true);
        foreach ($widths as $width) {
            $scaled = $width === $sourceWidth ? $source : imagescale($source, $width, -1, IMG_BILINEAR_FIXED);
            if ($scaled === false) {
                throw new \RuntimeException('Bild lässt sich nicht verkleinern.');
            }
            imagepalettetotruecolor($scaled);
            imagealphablending($scaled, false);
            imagesavealpha($scaled, true);
            $tmp = "$this->dir/.tmp-$base-$width";
            if (!imagewebp($scaled, $tmp, 82) || !rename($tmp, "$this->dir/$base-$width.webp")) {
                @unlink($tmp);
                throw new \RuntimeException('Bild lässt sich nicht speichern.');
            }
            @chmod("$this->dir/$base-$width.webp", 0o644);
        }

        return $base;
    }

    /** @return list<array{name: string, widths: list<int>}> neueste zuerst */
    public function all(): array
    {
        $found = [];
        foreach (glob($this->dir . '/*-*.webp') ?: [] as $file) {
            if (preg_match('/^([a-z0-9-]+)-(\d+)\.webp$/', basename($file), $m) === 1) {
                $found[$m[1]]['widths'][] = (int) $m[2];
                $found[$m[1]]['time'] = max($found[$m[1]]['time'] ?? 0, (int) filemtime($file));
            }
        }
        uksort($found, fn(string $a, string $b) => [$found[$b]['time'], $b] <=> [$found[$a]['time'], $a]);

        return array_map(
            function (string $name) use ($found): array {
                $widths = $found[$name]['widths'];
                sort($widths);

                return ['name' => $name, 'widths' => $widths];
            },
            array_keys($found),
        );
    }

    /** Löscht alle Größen eines Bildes. @return bool false, wenn es das Bild nicht gibt */
    public function delete(string $name): bool
    {
        $widths = $this->widths($name);
        foreach ($widths as $width) {
            unlink("$this->dir/$name-$width.webp");
        }

        return $widths !== [];
    }

    public function exists(string $name): bool
    {
        return $this->widths($name) !== [];
    }

    /** @return array{src: string, srcset: string, width: int, height: int}|null */
    public function info(string $name): ?array
    {
        return $this->describe($name, $this->widths($name));
    }

    /** @return list<array{name: string, src: string, srcset: string, width: int, height: int}> alle Bilder samt info(), neueste zuerst; liest den Ordner nur einmal */
    public function gallery(): array
    {
        $images = [];
        foreach ($this->all() as ['name' => $name, 'widths' => $widths]) {
            $info = $this->describe($name, $widths);
            $info !== null && $images[] = ['name' => $name] + $info;
        }

        return $images;
    }

    /**
     * @param list<int> $widths aufsteigend
     * @return array{src: string, srcset: string, width: int, height: int}|null
     */
    private function describe(string $name, array $widths): ?array
    {
        if ($widths === []) {
            return null;
        }
        $fitting = array_filter($widths, fn(int $w) => $w <= self::SRC_WIDTH);
        $srcWidth = $fitting === [] ? min($widths) : max($fitting);
        $size = @getimagesize("$this->dir/$name-$srcWidth.webp");
        if ($size === false) {
            return null;
        }

        return [
            'src' => self::URL . "/$name-$srcWidth.webp",
            'srcset' => implode(', ', array_map(fn(int $w) => self::URL . "/$name-$w.webp {$w}w", $widths)),
            'width' => $size[0],
            'height' => $size[1],
        ];
    }

    /** @return list<int> */
    private function widths(string $name): array
    {
        if (!Slug::valid($name)) {
            return [];
        }
        $widths = [];
        foreach (glob("$this->dir/$name-*.webp") ?: [] as $file) {
            if (preg_match('/^' . preg_quote($name, '/') . '-(\d+)\.webp$/', basename($file), $m) === 1) {
                $widths[] = (int) $m[1];
            }
        }
        sort($widths);

        return $widths;
    }

    /** Zu wenig Speicher beendet PHP ohne Fehlermeldung; also vorher anheben oder verständlich ablehnen. */
    private static function reserveMemory(int $bytes): void
    {
        $fits = static function () use ($bytes): bool {
            $limit = ini_parse_quantity((string) ini_get('memory_limit'));

            return $limit <= 0 || memory_get_usage(true) + $bytes <= $limit;
        };
        if (!$fits()) {
            @ini_set('memory_limit', '512M');
            $fits() || throw new \InvalidArgumentException('Das Bild hat für diesen Server zu viele Pixel. Bitte vorher verkleinern.');
        }
    }

    /** Handy-Fotos tragen die Drehung nur im EXIF; nach dem Neukodieren wäre das verloren. */
    private function rotated(\GdImage $image, string $file): \GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($file) : false;
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
