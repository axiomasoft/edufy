<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

class ResolveStyleProfile
{
    public function forModule(string $moduleId): ?string
    {
        OwnerAdmission::require('content.application.content.pipeline.resolvestyleprofile.forModule');
        $module = CntModule::query()->whereKey($moduleId)->first();
        if ($module === null) {
            return null;
        }

        $course = CntCourse::query()->whereKey($module->course_id)->first();

        return $course?->style_profile_id;
    }
}
