<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;

/** Invariant 63 — generation jobs must reference ai_tasks. */
final readonly class VidJobsWithoutAiTaskDetector
{
    public function violationCount(): int
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.detectors.vidjobswithoutaitaskdetector.violationCount');
        return (int) DB::table('vid_generation_jobs')->whereNull('ai_task_id')->count();
    }
}
