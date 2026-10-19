<?php

declare(strict_types=1);

namespace Social\Application\Surfaces;

use Illuminate\Support\Facades\DB;
use Social\Application\Ports\School\SchoolAudience;
use Social\Application\SocialGateException;
use Social\Domain\Models\ClassSurface;
use Social\Infrastructure\Composition\OwnerAdmission;
use Social\Infrastructure\Persistence\ClassSurfaceStoreRepository;

final readonly class ArchiveClassSurface
{
    public function __construct(private ClassSurfaceStoreRepository|false|null $surfaces = null) {}

    public function execute(string $classId, ?string $archivedBy = null): ClassSurface
    {
        OwnerAdmission::require('community.application.surfaces.archiveclasssurface.execute');

        return DB::transaction(callback: function () use ($classId, $archivedBy): ClassSurface {
            /** @var array{school_id: string, class_id: string, year_is_current: bool} $class */
            $class = app(SchoolAudience::class)->classArchiveFacts(classId: $classId);

            if ($class['year_is_current']) {
                throw new SocialGateException('Class surface cannot be archived before academic year completion.');
            }

            return OwnerAdmission::resolve($this->surfaces, ClassSurfaceStoreRepository::class)->archive(
                schoolId: $class['school_id'],
                classId: $class['class_id'],
                archivedBy: $archivedBy,
            );
        });
    }
}
