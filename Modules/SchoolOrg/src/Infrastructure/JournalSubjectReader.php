<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader as Reader;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class JournalSubjectReader implements Reader
{
    public function subjects(array $ids): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($ids)), 200) as $batch) {
            foreach (ClassSubject::query()->whereIn(column: 'id', values: $batch)->get() as $row) {
                $result[$row->id] = new JournalSubjectData(schoolId: $row->school_id, classId: $row->class_id, groupId: $row->group_id, teacherId: $row->teacher_id, scaleId: $row->scale_id);
            }
        }

        return $result;
    }

    public function groupContains(string $groupId, string $studentId, string $date): bool
    {
        return ClassGroupMember::query()->where(column: 'group_id', operator: '=', value: $groupId)->where(column: 'student_id', operator: '=', value: $studentId)->exists();
    }

    public function termContains(string $termId, string $subjectId, string $date): bool
    {
        $subject = ClassSubject::query()->findOrFail($subjectId);
        $year = $subject->class_id !== null ? SchoolClass::query()->findOrFail($subject->class_id)->academic_year_id : ClassGroup::query()->findOrFail($subject->group_id)->academic_year_id;

        return AcademicTerm::query()->whereKey($termId)->where(column: 'academic_year_id', operator: '=', value: $year)->where(column: 'starts_on', operator: '<=', value: $date)->where(column: 'ends_on', operator: '>=', value: $date)->exists();
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function groupMembersAmong(string $groupId, array $studentIds, string $date): array
    {
        $ids = [];
        foreach (array_chunk(array_values(array_unique($studentIds)), 200) as $batch) {
            $query = ClassGroupMember::query()->where('group_id', $groupId)->whereIn('student_id', $batch)->where('joined_at', '<=', $date);
            $ids = [...$ids, ...(clone $query)->whereNull('left_at')->pluck('student_id')->all(), ...(clone $query)->where('left_at', '>', $date)->pluck('student_id')->all()];
        }

        return array_values(array_unique($ids));
    }
}
