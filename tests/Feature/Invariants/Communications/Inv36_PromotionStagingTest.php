<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;
use Social\Application\Posts\PromotePost;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Detectors\PromotedWithoutPendingDetector;
use Social\Infrastructure\Drivers\FakeSocialDriver;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 36', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => app(PromotedWithoutPendingDetector::class)->postMetaIds()))->toBe([]);
    });

    it('detector returns promoted post meta rows', function (): void {
        $school = School::factory()->create();
        $meta = communicationsRunForSchool(schoolId: $school->id, operation: fn () => PostMeta::factory()->create([
            'school_id' => $school->id,
            'source_post_ref' => 'source-ref',
        ]));
        expect(communicationsRunDetector(fn () => app(PromotedWithoutPendingDetector::class)->postMetaIds()))->toBe([(string) $meta->id]);
    });

    it('does not create a public post before human confirmation', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $school = School::factory()->create();
        $director = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $director): void {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $director->id, 'position' => 'director']);
            $meta = app(PromotePost::class)->handle(
                authorUserId: $director->id,
                sourcePostRef: '01934567-89ab-7def-8123-456789abcdef',
                schoolId: $school->id,
                body: 'public copy',
            );
            expect($meta->sockit_post_ref)->toBeNull()
                ->and($meta->confirmed_at)->toBeNull()
                ->and(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
                ->and(app(FakeSocialDriver::class)->posts)->toBe([]);
        });
    });
});
