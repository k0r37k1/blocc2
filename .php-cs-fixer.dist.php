<?php

declare(strict_types=1);

// Code-Stil: PER-CS (Nachfolger von PSR-12) und die Schreibweisen von PHP 8.5. Bewusst nur Regeln, die das Verhalten nicht ändern können.
$finder = new PhpCsFixer\Finder()
    ->in([__DIR__ . '/app', __DIR__ . '/bin', __DIR__ . '/config', __DIR__ . '/modules', __DIR__ . '/public', __DIR__ . '/tests'])
    ->notPath('local.php') // eigene Einstellungen, nicht versioniert
    ->append([__FILE__]);

return new PhpCsFixer\Config()
    ->setUnsupportedPhpVersionAllowed(true) // lokal läuft PHP 8.6; die Prüfung auf GitHub nutzt 8.5
    ->setRules([
        '@PER-CS' => true,
        '@PHP8x5Migration' => true,
    ])
    ->setFinder($finder);
