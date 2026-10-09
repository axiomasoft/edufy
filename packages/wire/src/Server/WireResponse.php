<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

final readonly class WireResponse
{
    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function __construct(public int $status, public array $body, public array $headers = []) {}

    public function json(): string
    {
        return json_encode($this->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
