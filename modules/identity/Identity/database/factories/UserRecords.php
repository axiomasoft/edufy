<?php

declare(strict_types=1);

namespace Identity\Database\Factories;

use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;

final class UserRecords
{
    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    public static function linkParent(string $parentId, string $studentId): ParentLink
    {
        return ParentLink::query()->create([
            'parent_id' => $parentId,
            'student_id' => $studentId,
        ]);
    }
}
