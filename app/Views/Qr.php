<?php

declare(strict_types=1);

namespace Blocc\Views;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** QR-Code als SVG. Entsteht lokal: Der Inhalt ist ein Geheimnis und darf zu keinem fremden Dienst. */
final class Qr
{
    private const QUIET = 4; // heller Rand in Modulen, vom Standard verlangt

    /** Immer dunkel auf Weiß, auch im Dunkelmodus: Viele Scanner lesen keine umgekehrten Codes. */
    public static function svg(string $content, string $label): string
    {
        $rows = self::rows($content);
        $size = count($rows);
        $path = '';
        foreach ($rows as $y => $row) {
            preg_match_all('/1+/', $row, $runs, PREG_OFFSET_CAPTURE);
            foreach ($runs[0] as [$run, $x]) {
                $width = strlen($run);
                $path .= "M$x {$y}h{$width}v1h-{$width}z";
            }
        }

        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $size $size\" shape-rendering=\"crispEdges\" role=\"img\" aria-label=\"" . htmlspecialchars($label, ENT_QUOTES | ENT_XML1) . "\"><path fill=\"#fff\" d=\"M0 0h{$size}v{$size}H0z\"/><path fill=\"#000\" d=\"$path\"/></svg>";
    }

    /** @return list<string> je Zeile eine Folge aus 0 und 1, samt Rand */
    private static function rows(string $content): array
    {
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M())->getMatrix();
        $size = $matrix->getWidth();
        $side = str_repeat('0', self::QUIET);
        $blank = array_fill(0, self::QUIET, str_repeat('0', $size + 2 * self::QUIET));
        $rows = [];
        for ($y = 0; $y < $size; $y++) {
            $row = $side;
            for ($x = 0; $x < $size; $x++) {
                $row .= $matrix->get($x, $y) === 1 ? '1' : '0';
            }
            $rows[] = $row . $side;
        }

        return [...$blank, ...$rows, ...$blank];
    }
}
