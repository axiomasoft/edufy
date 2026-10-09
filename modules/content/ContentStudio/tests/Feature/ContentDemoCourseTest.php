<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Publication\ContentAcceptanceCheck;
use ContentStudio\Database\Seeders\ContentDemoCourseSeeder;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    require_once dirname(__DIR__, 5).'/tests/Feature/Invariants/ContentEngine/support.php';
    contentInvariantBindAudit();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('seeds a demo course through the full publication pipeline', function (): void {
    $this->seed(ContentDemoCourseSeeder::class);

    $course = CntCourse::query()->where('title', ContentDemoCourseSeeder::DEMO_COURSE_TITLE)->first();
    expect($course)->not->toBeNull();

    $published = CntModule::query()
        ->where('course_id', $course->id)
        ->where('status', ContentModuleStatus::Published->value)
        ->get();

    expect($published->count())->toBeGreaterThanOrEqual(1);
    foreach ($published as $module) {
        expect($module->age_rating)->not->toBeNull()
            ->and($module->production_manifest)->toBeArray();
    }

    $course->load('kbEntry.source');
    $source = $course->kbEntry?->source;
    expect($source?->source_type)->toBe(KbSourceType::ExtractedMethodology)
        ->and(app(ContentAcceptanceCheck::class)->passes())->toBeTrue();
});
