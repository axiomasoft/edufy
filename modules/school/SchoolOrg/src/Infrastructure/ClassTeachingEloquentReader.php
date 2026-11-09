<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Carbon\CarbonImmutable;
use SchoolOrg\Contracts\ClassTeachingEnumerator;
use SchoolOrg\Contracts\ClassTeachingReader;
use SchoolOrg\Contracts\TeachingClassesData;
use SchoolOrg\Domain\Models\ClassSubject;

final readonly class ClassTeachingEloquentReader implements ClassTeachingEnumerator, ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool
    {
        return ClassSubject::query()
            ->where(column: 'teacher_id', operator: '=', value: $userId)
            ->where(column: 'class_id', operator: '=', value: $classId)
            ->exists();
    }

    public function teachingClasses(string $userId): TeachingClassesData
    {
        $rows = ClassSubject::query()
            ->where(column: 'teacher_id', operator: '=', value: $userId)
            ->whereNotNull('class_id')
            ->get(['class_id', 'updated_at']);
        $ids = [];
        $latest = null;
        foreach ($rows as $row) {
            $classId = $row->class_id;
            if (is_string($classId)) {
                $ids[$classId] = true;
            }
            $updated = $row->getAttribute('updated_at');
            if ($updated !== null) {
                $moment = CarbonImmutable::instance($updated);
                $latest = $latest === null || $moment->greaterThan($latest) ? $moment : $latest;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return new TeachingClassesData(classIds: $ids, latestUpdate: $latest);
    }
}
