<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Contracts\SchoolParticipantsReader;
use Contingent\Domain\Models\SchoolEnrollment;

final readonly class SchoolParticipantsEloquentReader implements SchoolParticipantsReader
{
    private const int PAGE = 100;

    public function page(string $schoolId, ?string $cursor): array
    {
        $model = new SchoolEnrollment;
        $query = SchoolEnrollment::query()
            ->where($model->qualifyColumn('school_id'), $schoolId)
            ->whereIn($model->qualifyColumn('status'), ['active', 'academic_leave']);
        if (is_string($cursor) && $cursor !== '') {
            $query->where($model->qualifyColumn('student_id'), '>', $cursor);
        }
        /** @var list<string> $ids */
        $ids = array_values(array_map('strval', $query->distinct()->orderBy($model->qualifyColumn('student_id'))
            ->limit(self::PAGE)->pluck($model->qualifyColumn('student_id'))->all()));

        return [
            'participant_ids' => $ids,
            'next_cursor' => count($ids) === self::PAGE ? $ids[self::PAGE - 1] : null,
        ];
    }
}
