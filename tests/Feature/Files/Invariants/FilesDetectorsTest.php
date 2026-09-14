<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Files\Domain\Detectors\HeldPurgeCandidatesDetector;
use Files\Domain\Detectors\MorphlessFkDetector;
use Files\Domain\Detectors\OrphanFilesDetector;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('returns deliberately corrupted file rows from every operational detector', function (): void {
    $school = School::factory()->create();
    $uploader = User::factory()->create();
    $now = CarbonImmutable::parse('2026-09-14 12:00:00 UTC');

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $uploader, $now): void {
        $orphan = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $uploader->id, 'created_at' => $now->subDays(2)]);
        $morphless = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $uploader->id, 'attachable_type' => 'journal.absence_episode', 'attachable_id' => null]);
        $held = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $uploader->id, 'created_at' => $now->subYears(2), 'retention_hold_reason' => 'academic_archive', 'retention_hold_until' => $now->addDay()]);

        expect(app(OrphanFilesDetector::class)->idsOlderThan(before: $now->subDay()))->toContain($orphan->id)
            ->and(app(MorphlessFkDetector::class)->ids())->toContain($morphless->id)
            ->and(app(HeldPurgeCandidatesDetector::class)->ids(olderThan: $now->subYear(), at: $now))->toContain($held->id);
    });
});
