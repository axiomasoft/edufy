<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Platform\Domain\Models\ModelSnapshot;
use SchoolOrg\Contracts\ActiveStudentRoster;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;

final readonly class ClassSubjectStudentEloquentReader implements ClassSubjectStudentReader
{
    public function __construct(private ActiveStudentRoster $students) {}

    public function studentIds(string $classSubjectId): array
    {
        $subject = ClassSubject::query()->findOrFail($classSubjectId);

        if ($subject->class_id !== null) {
            return $this->students->forClass(classId: $subject->class_id);
        }

        $studentIds = ModelSnapshot::stringList(ClassGroupMember::query()
            ->where(column: 'group_id', operator: '=', value: $subject->group_id)
            ->whereNull('left_at')
            ->orderBy(column: 'student_id')
            ->pluck(column: 'student_id')
            ->all());

        return $this->students->among(studentIds: $studentIds);
    }
}
