<?php

declare(strict_types=1);

namespace Blocc\Core;

final readonly class Request
{
    /**
     * @param array<string, string> $post nur String-Werte (Arrays aus Formularen werden vorher verworfen)
     * @param array<string, string> $query dasselbe für die URL-Parameter
     * @param array<string, array{tmp_name: string, name: string}> $files hochgeladene Dateien aus Upload::fromFiles(); leerer tmp_name = nicht vollständig angekommen
     * @param bool $cut die Anfrage war größer als post_max_size, PHP hat alle Felder verworfen
     * @param string $device Cookie eines bekannten Browsers, ungeprüft (siehe Auth::counter())
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $post,
        public string $ip,
        public int $now,
        public Session $session,
        public array $query = [],
        public array $files = [],
        public bool $cut = false,
        public string $agent = '',
        public string $device = '',
    ) {}
}
