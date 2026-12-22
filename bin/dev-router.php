<?php

declare(strict_types=1);

// Router-Skript für `php -S` (nur Entwicklung): vorhandene Dateien in public/ direkt ausliefern, sonst index.php.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($path) && $path !== '/' && is_file(__DIR__ . '/../public' . $path) && !str_ends_with($path, '.php') && !str_starts_with(basename($path), '.') && !str_contains($path, '..')) {
    return false;
}
require __DIR__ . '/../public/index.php';
