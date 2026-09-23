<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Illuminate\Database\Eloquent\Builder;
use Platform\Domain\Models\ModelSnapshot;
use SchoolOrg\Contracts\JournalPeriodData;
use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader as Reader;
use SchoolOrg\Contracts\JournalTermData;
use SchoolOrg\Contracts\JournalTermResolution;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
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
                $owner = $row->class_id === null
                    ? ClassGroup::query()->findOrFail($row->group_id)
                    : SchoolClass::query()->findOrFail($row->class_id);
                $result[$row->id] = new JournalSubjectData(
                    schoolId: $row->school_id,
                    classId: $row->class_id,
                    groupId: $row->group_id,
                    teacherId: $row->teacher_id,
                    scaleId: $row->scale_id,
                    academicYearId: $owner->academic_year_id,
                    disciplineId: (string) $row->discipline_id,
                    grade: $owner instanceof SchoolClass ? $owner->grade : null,
                );
            }
        }

        return $result;
    }

    public function groupContains(string $groupId, string $studentId, string $date): bool
    {
        $members = ClassGroupMember::query()
            ->where(column: 'group_id', operator: '=', value: $groupId)
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'joined_at', operator: '<=', value: $date);

        return (clone $members)->whereNull('left_at')->exists()
            || (clone $members)->where(column: 'left_at', operator: '>', value: $date)->exists();
    }

    /**
     * @return list<string>
     */
    public function groupMemberIds(string $groupId, string $date): array
    {
        $members = ClassGroupMember::query()
            ->where(column: 'group_id', operator: '=', value: $groupId)
            ->where(column: 'joined_at', operator: '<=', value: $date);
        $activeIds = ModelSnapshot::stringList((clone $members)->whereNull('left_at')->orderBy('student_id')->pluck('student_id')->all());
        $futureExitIds = ModelSnapshot::stringList((clone $members)->where(column: 'left_at', operator: '>', value: $date)->orderBy('student_id')->pluck('student_id')->all());

        return array_values(array_unique([...$activeIds, ...$futureExitIds]));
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
            $ids = [
                ...$ids,
                ...ModelSnapshot::stringList((clone $query)->whereNull('left_at')->pluck('student_id')->all()),
                ...ModelSnapshot::stringList((clone $query)->where('left_at', '>', $date)->pluck('student_id')->all()),
            ];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $classIds
     * @return list<string>
     */
    public function activeTeachingIds(string $studentId, array $classIds, string $startsOn, string $endsOn): array
    {
        $members = ClassGroupMember::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'joined_at', operator: '<=', value: $endsOn);
        $groupIds = array_values(array_unique([
            ...ModelSnapshot::stringList((clone $members)->whereNull('left_at')->pluck('group_id')->all()),
            ...ModelSnapshot::stringList((clone $members)->where(column: 'left_at', operator: '>', value: $startsOn)->pluck('group_id')->all()),
        ]));

        if ($classIds === [] && $groupIds === []) {
            return [];
        }

        $ids = $classIds === []
            ? []
            : ModelSnapshot::stringList(ClassSubject::query()->whereIn('class_id', $classIds)->pluck('id')->all());
        if ($groupIds !== []) {
            $ids = [...$ids, ...ModelSnapshot::stringList(ClassSubject::query()->whereIn('group_id', $groupIds)->pluck('id')->all())];
        }

        sort($ids);

        return array_values(array_unique($ids));
    }

    public function termPeriod(string $termId): ?JournalPeriodData
    {
        $term = $this->term(termId: $termId);

        if ($term === null) {
            return null;
        }

        return new JournalPeriodData(startsOn: $term->startsOn, endsOn: $term->endsOn);
    }

    public function yearPeriod(string $academicYearId): ?JournalPeriodData
    {
        $year = AcademicYear::query()->find($academicYearId);

        if ($year === null) {
            return null;
        }

        return new JournalPeriodData(startsOn: $year->starts_on->toDateString(), endsOn: $year->ends_on->toDateString());
    }

    public function term(string $termId): ?JournalTermData
    {
        $term = AcademicTerm::query()->find($termId);

        return $term === null ? null : $this->termData(term: $term);
    }

    public function resolveTerms(string $subjectId, string $date): JournalTermResolution
    {
        $subject = $this->subjects(ids: [$subjectId])[$subjectId] ?? null;
        if ($subject === null) {
            return new JournalTermResolution(terms: []);
        }

        $matching = AcademicTerm::query()
            ->where(column: 'school_id', operator: '=', value: $subject->schoolId)
            ->where(column: 'academic_year_id', operator: '=', value: $subject->academicYearId)
            ->where(column: 'starts_on', operator: '<=', value: $date)
            ->where(column: 'ends_on', operator: '>=', value: $date);

        $ids = $subject->grade === null
            ? ModelSnapshot::stringList($matching->orderBy('id')->pluck('id')->all())
            : $this->termIdsMatchingGrade(query: $matching, grade: $subject->grade);

        $terms = AcademicTerm::query()->whereIn('id', $ids)->orderBy('id')->get();

        return new JournalTermResolution(
            terms: array_values(
                $terms->map(fn (AcademicTerm $term): JournalTermData => $this->termData(term: $term))->all(),
            ),
        );
    }

    /**
     * @param  Builder<AcademicTerm>  $query
     * @return list<string>
     */
    private function termIdsMatchingGrade(Builder $query, int $grade): array
    {
        return array_values(array_unique([
            ...$this->termIdsMatchingGradeTo(query: (clone $query)->whereNull('grade_from'), grade: $grade),
            ...$this->termIdsMatchingGradeTo(query: (clone $query)->where(column: 'grade_from', operator: '<=', value: $grade), grade: $grade),
        ]));
    }

    /**
     * @param  Builder<AcademicTerm>  $query
     * @return list<string>
     */
    private function termIdsMatchingGradeTo(Builder $query, int $grade): array
    {
        return array_values(array_unique([
            ...ModelSnapshot::stringList((clone $query)->whereNull('grade_to')->pluck('id')->all()),
            ...ModelSnapshot::stringList((clone $query)->where(column: 'grade_to', operator: '>=', value: $grade)->pluck('id')->all()),
        ]));
    }

    private function termData(AcademicTerm $term): JournalTermData
    {
        return new JournalTermData(
            id: $term->id,
            schoolId: $term->school_id,
            academicYearId: $term->academic_year_id,
            startsOn: $term->starts_on->toDateString(),
            endsOn: $term->ends_on->toDateString(),
            gradeFrom: $term->grade_from,
            gradeTo: $term->grade_to,
        );
    }
}
