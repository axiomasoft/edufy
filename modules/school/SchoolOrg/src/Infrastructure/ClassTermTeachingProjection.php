<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\SessionInventoryUnavailable;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;

/** Internal SQL projection. Caller owns admission and the top-level read-only snapshot. */
final class ClassTermTeachingProjection
{
    public function collect(ClassTermContext $context, int $rowLimit): array
    {
        $groupQuery = ClassGroup::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'kind', 'is_active', 'created_at', 'updated_at']);
        $groups = $this->rows((clone $groupQuery)->where('class_id', $context->selection->classId), $rowLimit);
        $streams = $this->rows((clone $groupQuery)->whereNull('class_id')->where('academic_year_id', $context->selection->academicYearId), $rowLimit);
        $groups = [...$groups, ...$streams];
        if (count($groups) > $rowLimit) {
            throw new SessionInventoryUnavailable('teaching_scan_limit');
        }
        $subjectQuery = ClassSubject::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
            ->select(['id', 'school_id', 'class_id', 'group_id', 'discipline_id', 'created_at', 'updated_at']);
        $subjects = array_column($this->rows((clone $subjectQuery)->where('class_id', $context->selection->classId), $rowLimit), null, 'id');
        foreach (array_chunk(array_column($groups, 'id'), 200) as $batch) {
            foreach ($this->rows((clone $subjectQuery)->whereIn('group_id', $batch), $rowLimit) as $row) {
                $subjects[$row['id']] = $row;
            }
            if (count($subjects) > $rowLimit) {
                throw new SessionInventoryUnavailable('teaching_scan_limit');
            }
        }

        return [$groups, array_values($subjects)];
    }

    private function rows(Builder $query, int $limit): array
    {
        $rows = [];
        foreach ($query->orderBy('id')->limit($limit + 1)->get() as $row) {
            $projection = $row->getAttributes();
            foreach ($projection as $key => $value) {
                $projection[$key] = match (true) {
                    $value === null => null,
                    $key === 'is_active' => (bool) $value,
                    in_array($key, ['created_at', 'updated_at'], true) => (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                    default => (string) $value,
                };
            }
            $rows[] = $projection;
        }
        if (count($rows) > $limit) {
            throw new SessionInventoryUnavailable('teaching_scan_limit');
        }

        return $rows;
    }
}
