<?php

declare(strict_types=1);

namespace Blocc\Core;

final readonly class Response
{
    public const HTML = 'text/html; charset=utf-8';

    /**
     * @param array<string, string> $headers
     * @param string|null $file temporäre Datei statt body (große Downloads); wird beim Ausliefern gelöscht
     */
    public function __construct(public int $status, public string $body, public array $headers = [], public ?string $file = null) {}

    public function withoutBody(): self
    {
        return new self($this->status, '', $this->headers);
    }
}
