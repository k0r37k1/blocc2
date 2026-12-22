<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Adresse des Blogs aus der Anfrage, z. B. https://example.org. */
final class SiteUrl
{
    /** @param array<string, mixed> $server */
    public static function fromRequest(array $server): string
    {
        $host = is_string($server['HTTP_HOST'] ?? null) ? strtolower($server['HTTP_HOST']) : '';
        $https = !in_array($server['HTTPS'] ?? 'off', ['', 'off'], true) || ($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

        return ($https ? 'https://' : 'http://') . (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?\z/', $host) === 1 ? $host : 'localhost');
    }
}
