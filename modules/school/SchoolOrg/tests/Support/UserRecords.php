<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

/** C1.1: replaces Identity\Database\Factories\UserRecords in school tests; an account is a canonical id only. */
final class UserRecords
{
    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes = []): CanonicalAccount
    {
        return CanonicalAccount::factory()->create($attributes);
    }
}
