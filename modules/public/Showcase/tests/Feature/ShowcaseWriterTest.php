<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;
use Showcase\Contracts\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Enums\PageStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Page;
use Showcase\Domain\Models\Site;

uses(RefreshDatabase::class);

it('creates and publishes a site through the showcase writer', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();
    $admin = User::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $admin): void {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $admin->id, 'position' => 'admin']);
        $writer = app(ShowcaseWriter::class);
        $siteId = $writer->createSite(schoolId: $school->id, slug: 'demo-school', title: 'Demo School');
        $writer->publishSite(siteId: $siteId, actorId: $admin->id);

        $site = Site::query()->findOrFail($siteId);
        expect($site->slug)->toBe('demo-school')
            ->and($site->is_published)->toBeTrue();
    });
});

it('upserts pages and enforces unique site slug pairs', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();
    $admin = User::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $admin): void {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $admin->id, 'position' => 'admin']);
        $writer = app(ShowcaseWriter::class);
        $siteId = $writer->createSite(schoolId: $school->id, slug: 'site-a', title: 'Site A');

        $firstPageId = $writer->upsertPage(siteId: $siteId, slug: 'home', title: 'Home', blocks: [['type' => 'hero']]);
        $secondPageId = $writer->upsertPage(siteId: $siteId, slug: 'home', title: 'Home Updated', blocks: [['type' => 'text']]);
        $writer->publishPage(pageId: $secondPageId, actorId: $admin->id);

        expect($firstPageId)->toBe($secondPageId)
            ->and(Page::query()->where('site_id', $siteId)->count())->toBe(1)
            ->and(Page::query()->findOrFail($secondPageId)->title)->toBe('Home Updated')
            ->and(Page::query()->findOrFail($secondPageId)->status)->toBe(PageStatus::Published);
    });
});

it('records child grade for a public request through the writer facade during review', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();
    $admin = User::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $admin): void {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $admin->id, 'position' => 'admin', 'is_active' => true]);
        $site = Site::factory()->create([
            'school_id' => $school->id,
            'is_published' => true,
            'published_at' => now(),
        ]);
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);
        $writer->supplementChildGrade(requestId: $requestId, actorId: $admin->id, childGrade: 8);

        expect(EnrollmentRequest::query()->findOrFail($requestId)->child_grade)->toBe(8)
            ->and(EnrollmentRequest::query()->findOrFail($requestId)->status)->toBe(EnrollmentRequestStatus::Contacted);
    });
});
