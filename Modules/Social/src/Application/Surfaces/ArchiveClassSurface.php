<?php

declare(strict_types=1);

namespace Social\Application\Surfaces;

use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Application\SocialGateException;
use Social\Domain\Models\ClassSurface;
use Social\Infrastructure\Persistence\ClassSurfaceStoreRepository;

final readonly class ArchiveClassSurface
{
    public function __construct(private ClassSurfaceStoreRepository $surfaces) {}

    public function execute(string $classId, ?string $archivedBy = null): ClassSurface
    {
        return DB::transaction(callback: function () use ($classId, $archivedBy): ClassSurface {
            $class = SchoolClass::query()->findOrFail($classId);
            $year = AcademicYear::query()->findOrFail($class->academic_year_id);

            if ($year->is_current) {
                throw new SocialGateException('Class surface cannot be archived before academic year completion.');
            }

            return $this->surfaces->archive(
                schoolId: $class->school_id,
                classId: $class->id,
                archivedBy: $archivedBy,
            );
        });
    }
}
