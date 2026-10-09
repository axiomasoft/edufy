<?php

declare(strict_types=1);

namespace Social\Infrastructure\Persistence;

use Social\Domain\Models\ClassSurface;
use Social\Infrastructure\Composition\OwnerAdmission;

final class ClassSurfaceStoreRepository
{
    public function archive(string $schoolId, string $classId, ?string $archivedBy = null): ClassSurface
    {
        OwnerAdmission::require('community.infrastructure.persistence.classsurfacestorerepository.archive');
        $surface = ClassSurface::query()->firstOrCreate(
            attributes: ['class_id' => $classId],
            values: ['school_id' => $schoolId],
        );

        if ($surface->archived_at !== null) {
            return $surface;
        }

        $surface->update([
            'archived_at' => now(),
            'archived_by' => $archivedBy,
        ]);

        return $surface->refresh();
    }
}
