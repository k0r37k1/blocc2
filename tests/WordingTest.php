<?php

declare(strict_types=1);

namespace Blocc\Tests;

use PHPUnit\Framework\TestCase;

/** Ein Begriff je Sache in der ganzen Oberfläche. */
final class WordingTest extends TestCase
{
    public function testTemplatesUseTheAgreedTerms(): void
    {
        $old = ['Verwaltung', 'Eigener Code', 'Adresse (Slug)', 'Angaben', 'Kurzfassung', 'Titelbild', 'Alternativtext', 'Sicherung', 'Untertitel',
            'Dunkelmodus', 'Hervorhebung', 'Fußzeile', 'Kopfzeile', 'Ersatzcode', 'Zwei-Faktor-Anmeldung', 'Weiterlesen', 'Kurzvorstellung', 'Zeilenbreite'];
        foreach ([...glob(__DIR__ . '/../app/Views/admin/*.latte') ?: [], ...glob(__DIR__ . '/../themes/classic/*.latte') ?: [], ...glob(__DIR__ . '/../modules/*/*.latte') ?: []] as $file) {
            $text = (string) preg_replace('/\{\*.*?\*\}/s', '', (string) file_get_contents($file));
            foreach ($old as $term) {
                $this->assertStringNotContainsString($term, $text, basename($file));
            }
        }
    }
}
