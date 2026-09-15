<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Identity\Contracts\ParentRelationshipReader as Reader;
use Identity\Domain\Models\ParentLink;

final readonly class ParentRelationshipReader implements Reader
{
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($studentIds)), 200) as $batch) {
            $result = [...$result, ...ParentLink::query()->where(column: 'parent_id', operator: '=', value: $parentId)->whereIn(column: 'student_id', values: $batch)->pluck('student_id')->all()];
        }

        return array_values(array_unique($result));
    }

    public function parentsForStudents(array $studentIds): array
    {
        $parents = [];

        foreach (array_chunk(array_values(array_unique($studentIds)), 200) as $batch) {
            foreach (ParentLink::query()->whereIn(column: 'student_id', values: $batch)->get(['student_id', 'parent_id']) as $link) {
                $parents[$link->student_id][] = $link->parent_id;
            }
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $parents);
    }
}
