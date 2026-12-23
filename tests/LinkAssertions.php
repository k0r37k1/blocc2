<?php

declare(strict_types=1);

namespace Blocc\Tests;

/** Markup trägt Utility-Klassen; geprüft wird deshalb Ziel und Text, nicht die genaue Attributreihenfolge; dekorative Icons, versteckte Zusatztexte (auch „Löschen: Titel“) und Zähler im Link zählen nicht. */
trait LinkAssertions
{
    private function assertLink(string $html, string $href, string $text, string $message = ''): void
    {
        $pattern = '#<a\b[^>]*\shref="' . preg_quote($href, '#') . '"[^>]*>(?:<svg.*?</svg>)?\s*(?:<span class="sr-only">' . preg_quote($text, '#') . '(?:: [^<]*)?</span>|(?:<span class="(?:nav-label|line)">)?' . preg_quote($text, '#') . '(?:</span>)?)(?:<span class="sr-only">[^<]*</span>)?(?:<span[^>]*>\d+</span>)?(?:<svg.*?</svg>)?</a>#us';
        $this->assertMatchesRegularExpression($pattern, $html, $message !== '' ? $message : "Link {$href} «{$text}» fehlt");
    }
}
