<?php

declare(strict_types=1);

namespace Blocc\Core;

final readonly class Route
{
    /** @param array<string, string> $params */
    public function __construct(public string $name, public array $params = []) {}
}
