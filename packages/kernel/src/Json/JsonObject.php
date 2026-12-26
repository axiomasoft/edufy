<?php

declare(strict_types=1);

namespace Edufy\Kernel\Json;

final readonly class JsonObject
{
    /** @param array<string, mixed> $members */
    public function __construct(public array $members) {}
}
