<?php

declare(strict_types=1);

// Standardwerte. Rechner-/Host-spezifisches gehört in config/local.php (wird darübergelegt, nicht versioniert).
return [
    'title' => 'Mein Blog',              // Startwert; im Admin unter Einstellungen änderbar
    'tagline' => 'Frisch ausgepackt.',
    'url' => '',                         // leer = automatisch die Adresse, unter der du dich im Dashboard anmeldest
    'lang' => 'de',
    'timezone' => 'Europe/Berlin',
    'per_page' => 10,
    'debug' => false,                    // true: kein Seiten-Cache, Latte kompiliert bei Änderungen neu
];
