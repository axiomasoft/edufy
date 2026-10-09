<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;
use Showcase\Application\Ports\Community\PostMetaKind;
use Showcase\Domain\Models\Site;
use Social\Domain\Models\PostMeta;

uses(RefreshDatabase::class);

it('returns an empty news section and emits a diagnostic event when the social driver is missing', function (): void {
    config(['social.driver' => '']);
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runForSchool(schoolId: $school->id, operation: function () use ($school): void {
        Site::factory()->create([
            'school_id' => $school->id,
            'slug' => 'public-school',
            'is_published' => true,
            'published_at' => now(),
        ]);
        PostMeta::factory()->create([
            'school_id' => $school->id,
            'kind' => PostMetaKind::News,
            'sockit_post_ref' => 'news-ref-1',
        ]);
    });

    $response = $this->get('/showcase/public-school');

    $response->assertOk();
    $response->assertSee('Новостей пока нет.');

    $tenant->runForSchool(schoolId: $school->id, operation: function (): void {
        expect(DomainEventOutbox::query()->where('name', 'showcase.social.driver_unavailable')->count())->toBe(1);
    });
});
