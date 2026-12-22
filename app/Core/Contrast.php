<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Kontrastverhältnis nach WCAG 2.x (relative Luminanz). Schützt Akzentfarben aus den Einstellungen vor unlesbaren Werten. */
final class Contrast
{
    public const MINIMUM = 4.5;

    public static function isHex(string $value): bool
    {
        return preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', $value) === 1;
    }

    public static function passes(string $foreground, string $background, float $minimum = self::MINIMUM): bool
    {
        return self::ratio($foreground, $background) >= $minimum;
    }

    public static function ratio(string $a, string $b): float
    {
        [$light, $dark] = [self::luminance($a), self::luminance($b)];
        if ($light < $dark) {
            [$light, $dark] = [$dark, $light];
        }

        return ($light + 0.05) / ($dark + 0.05);
    }

    private static function luminance(string $hex): float
    {
        if (!self::isHex($hex)) {
            throw new \InvalidArgumentException("Keine Hex-Farbe: $hex");
        }
        $hex = substr($hex, 1);
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        [$r, $g, $b] = array_map(
            static function (string $channel): float {
                $c = hexdec($channel) / 255;

                return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            },
            str_split($hex, 2),
        );

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
