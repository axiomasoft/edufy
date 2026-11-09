<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

/** replaces Identity\Database\Factories\UserRecords in school tests; an account is a canonical id only. */
final class UserRecords
{
    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes = []): CanonicalAccount
    {
        return CanonicalAccount::factory()->create($attributes);
    }
}
