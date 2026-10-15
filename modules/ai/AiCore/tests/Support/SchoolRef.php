<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use Illuminate\Support\Str;

/**
 * C4.2-X2: a school is school/SchoolOrg-owned (another service); AiCore keeps only its id (and the morph value stored
 * for school holders). Test stand-in for SchoolOrg\Domain\Models\School: no foreign model, no table. create() also puts
 * the school's effective policy snapshot in place, as the platform would after the school exists.
 */
final class SchoolRef
{
    public const MORPH = 'SchoolOrg\\Domain\\Models\\School';

    /** @param array<string, mixed> $attributes */
    public function __construct(public readonly string $id, public readonly array $attributes = []) {}

    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes = []): self
    {
        $school = new self((string) ($attributes['id'] ?? Str::uuid7()), $attributes);
        AiPolicy::forSchool($school->id);

        return $school;
    }

    public function getMorphClass(): string
    {
        return self::MORPH;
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
