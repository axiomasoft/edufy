<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use LogicException;
use SchoolOrg\Contracts\ScheduleAudience;
use SchoolOrg\Contracts\ScheduleCalendarDay;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class ScheduleSourceReader implements ScheduleSource
{
    public function __construct(
        private TenantContext $tenant,
        private ?TenantSqlTransaction $sqlTx = null,
    ) {}

    public function activeSchoolIds(?string $afterId = null, int $limit = 100): array
    {
        if (! $this->tenant->isPlatform() || $limit < 1 || $limit > 100) {
            throw new LogicException('Обход школ требует явный platform-контекст и ограниченную пачку.');
        }

        return ModelSnapshot::stringList(School::query()->where('is_active', true)
            ->when($afterId !== null, fn ($query) => $query->where('id', '>', $afterId))
            ->orderBy('id')->limit($limit)->pluck('id')->all());
    }

    /**
     * @param  list<string>  $subjectIds
     * @return array<string, ScheduleAudience>
     */
    public function audiences(array $subjectIds): array
    {
        $subjects = ClassSubject::query()->whereIn('id', $subjectIds)->get();
        $classes = SchoolClass::query()->whereIn('id', $subjects->pluck('class_id')->filter()->all())->get()->keyBy('id');
        $groups = ClassGroup::query()->whereIn('id', $subjects->pluck('group_id')->filter()->all())->get()->keyBy('id');
        // Подгруппа имеет собственный класс; межклассовая группа параллели в каноне не содержит.
        $groupClasses = SchoolClass::query()->whereIn('id', $groups->pluck('class_id')->filter()->all())->get()->keyBy('id');
        $result = [];
        foreach ($subjects as $subject) {
            $group = $subject->group_id === null ? null : $groups->get($subject->group_id);
            $class = $subject->class_id === null ? null : $classes->get($subject->class_id);
            $class ??= $group === null ? null : $groupClasses->get($group->class_id);
            if ($class === null && $group === null) {
                throw new LogicException('Адресат преподавания недоступен в текущей школе.');
            }
            $academicYearId = $class === null ? $group->academic_year_id : $class->academic_year_id;
            $classActive = $class === null ? true : (bool) $class->is_active;
            $groupActive = $group === null ? true : (bool) $group->is_active;
            $result[$subject->id] = new ScheduleAudience(
                subjectId: $subject->id, classId: $subject->class_id, groupId: $subject->group_id,
                teacherId: $subject->teacher_id, academicYearId: $academicYearId,
                grade: $class === null ? null : (int) $class->grade,
                active: $classActive && $groupActive,
                calendarClassId: $class?->id,
            );
        }

        return $result;
    }

    public function calendar(string $date): array
    {
        return $this->sqlTx()->run(fn (): array => CalendarDay::query()->where('date', $date)->get()
            ->map(fn (CalendarDay $day): ScheduleCalendarDay => new ScheduleCalendarDay(
                type: $day->day_type,
                weekday: $day->moved_from_weekday === null ? null : (int) $day->moved_from_weekday,
                grade: $day->grade === null ? null : (int) $day->grade,
                classId: $day->class_id,
            ))->values()->all(), joinExisting: true);
    }

    public function assertRooms(array $roomIds): void
    {
        foreach (array_chunk(array_values(array_unique($roomIds)), 200) as $ids) {
            if (Room::query()->whereIn('id', $ids)->count() !== count($ids)) {
                throw new LogicException('Кабинет сессии должен принадлежать текущей школе.');
            }
        }
    }

    public function termStartsOn(ScheduleAudience $audience, string $date): string
    {
        if ($audience->grade === null) {
            throw new LogicException('H.9: term_relative требует определимой параллели аудитории; межклассовый поток её не содержит.');
        }
        $terms = AcademicTerm::query()->where('academic_year_id', $audience->academicYearId)
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->get()
            ->filter(fn (AcademicTerm $term): bool => $term->grade_from === null
                || ($term->grade_from <= $audience->grade && $term->grade_to >= $audience->grade));
        if ($terms->count() !== 1) {
            throw new LogicException('H.9: применимый учебный период отсутствует или неоднозначен.');
        }

        $term = $terms->first();
        if ($term === null) {
            throw new LogicException('H.9: применимый учебный период отсутствует или неоднозначен.');
        }

        return $term->starts_on->toDateString();
    }

    private function sqlTx(): TenantSqlTransaction
    {
        return $this->sqlTx ?? app(TenantSqlTransaction::class);
    }
}
