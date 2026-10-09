<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;

final readonly class DecomposeCourse
{
    public function execute(string $courseId, int $sequence, string $title, int $targetDurationMinutes = 12): CntModule
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.decomposecourse.execute');
        CntCourse::query()->whereKey($courseId)->firstOrFail();

        return CntModule::query()->create([
            'course_id' => $courseId,
            'sequence' => $sequence,
            'title' => $title,
            'target_duration_minutes' => $targetDurationMinutes,
            'status' => ContentModuleStatus::Decomposed->value,
        ]);
    }
}
