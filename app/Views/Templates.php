<?php

declare(strict_types=1);

namespace Blocc\Views;

use Blocc\Models\Settings;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use Latte\Runtime\Html;

final class Templates
{
    /** Latte legt das Cache-Verzeichnis nicht rekursiv an; auf einem frischen Host wäre sonst jede Seite ein 500. */
    public static function engine(string $themeDir, string $cacheDir, bool $autoRefresh): Engine
    {
        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0o755, true) && !is_dir($cacheDir)) {
            throw new \RuntimeException("Cache-Verzeichnis nicht anlegbar: $cacheDir");
        }
        $latte = new Engine();
        $latte->setCacheDirectory($cacheDir);
        $latte->setAutoRefresh($autoRefresh);
        $latte->setLoader(new FileLoader($themeDir));
        $latte->addFunction('icon', self::icon(...));
        $latte->addFunction('asset', self::asset(...));
        $latte->addFunction('networks', static fn(): array => Settings::NETWORKS);

        return $latte;
    }

    /** Adresse mit Inhalts-Hash: Browser dürfen die Datei lange behalten und holen sie nach einem Update trotzdem sofort neu. */
    public static function asset(string $url): string
    {
        static $hashes = [];
        $file = dirname(__DIR__, 2) . "/public$url";
        $hashes[$url] ??= is_file($file) ? substr((string) md5_file($file), 0, 8) : '';

        return $hashes[$url] === '' ? $url : "$url?v=$hashes[$url]";
    }

    /** Icon aus dem Sprite /assets/icons.svg; rein dekorativ, der Text daneben benennt die Aktion. */
    public static function icon(string $name, string $class = 'size-5'): Html
    {
        if (preg_match('/^[a-z0-9-]+$/', $name) !== 1) {
            throw new \InvalidArgumentException("Ungültiger Icon-Name: $name");
        }

        return new Html('<svg class="icon ' . htmlspecialchars($class, ENT_QUOTES) . '" aria-hidden="true" focusable="false"><use href="' . self::asset('/assets/icons.svg') . '#' . $name . '"></use></svg>');
    }
}
