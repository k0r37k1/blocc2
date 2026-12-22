<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Session-Daten plus Wünsche an die Verdrahtung (neue ID nach Login, Zerstören beim Logout); so bleibt der Admin ohne echte Session testbar. */
final class Session
{
    public bool $regenerate = false;
    public bool $destroy = false;

    /** @param array<string, mixed> $data */
    public function __construct(public array $data = []) {}
}
