<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\ClassTeachingReader;
use SchoolOrg\Domain\Models\ClassSubject;

final readonly class ClassTeachingEloquentReader implements ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool
    {
        return ClassSubject::query()
            ->where(column: 'teacher_id', operator: '=', value: $userId)
            ->where(column: 'class_id', operator: '=', value: $classId)
            ->exists();
    }
}
