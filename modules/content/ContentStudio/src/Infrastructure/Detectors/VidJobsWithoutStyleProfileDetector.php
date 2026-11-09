<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;

/** Invariant 65 — video/tts jobs require resolvable course style profile. */
final readonly class VidJobsWithoutStyleProfileDetector
{
    public function violationCount(): int
    {
        OwnerAdmission::require('content.infrastructure.detectors.vidjobswithoutstyleprofiledetector.violationCount');

        return (int) DB::table('vid_generation_jobs as j')
            ->join('cnt_modules as m', 'm.id', '=', 'j.module_id')
            ->join('cnt_courses as c', 'c.id', '=', 'm.course_id')
            ->whereIn('j.job_type', [VidJobType::VideoGen->value, VidJobType::Tts->value])
            ->whereNull('c.style_profile_id')
            ->count();
    }
}
