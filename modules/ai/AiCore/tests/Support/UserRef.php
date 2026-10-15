<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use Illuminate\Support\Str;

/**
 * C4.2-X2: users are identity-owned (another service); AiCore stores only opaque user ids. Test stand-in for
 * Identity\Domain\Models\User: an id plus the attributes a test set (read back as properties), no foreign table.
 */
final class UserRef
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public readonly string $id, public readonly array $attributes = []) {}

    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes = []): self
    {
        return new self((string) ($attributes['id'] ?? Str::uuid7()), $attributes);
    }

    public function getKey(): string
    {
        return $this->id;
    }

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }
}
