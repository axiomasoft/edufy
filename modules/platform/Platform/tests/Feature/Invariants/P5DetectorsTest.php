<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\TenantContext;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Notifications\Domain\Models\Notification;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Detectors\OverdueErasureDetector;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;
use Platform\Domain\Detectors\UnhandledRetentionDetector;
use Platform\Domain\Models\ErasureRequest;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('returns overdue erasure requests and missing personal-data registrations', function (): void {
    $now = CarbonImmutable::parse('2026-09-14 12:00:00 UTC');
    $subject = User::factory()->create();
    $actor = User::factory()->create();

    app(TenantContext::class)->runPlatform(operation: function () use ($subject, $actor, $now): void {
        $request = ErasureRequest::factory()->create([
            'subject_user_id' => $subject->id,
            'requested_by' => $actor->id,
            'requested_at' => $now->subDays(31),
            'sla_due_at' => $now->subDay(),
        ]);

        expect(app(OverdueErasureDetector::class)->ids(at: $now))->toBe([$request->id])
            ->and(app(UncoveredPersonalDataDetector::class)->models([File::class, MissingErasureRegistration::class]))->toBe([MissingErasureRegistration::class]);
    });
});

it('returns expired notifications if their retention policy is not registered', function (): void {
    $school = School::factory()->create();
    $user = User::factory()->create();
    $now = CarbonImmutable::parse('2026-09-14 12:00:00 UTC');

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $user, $now): void {
        $notification = Notification::factory()->create(['school_id' => $school->id, 'notifiable_id' => $user->id, 'created_at' => $now]);
        $registry = Mockery::mock(DataLifecycleRegistry::class);
        $registry->shouldReceive('policyFor')->with(Notification::class)->andThrow(new LogicException('missing'));

        expect((new UnhandledRetentionDetector(registry: $registry))->idsOlderThan(modelClass: Notification::class, before: $now->addSecond()))->toBe([$notification->id]);
    });
});

#[PersonalData(subject: 'user_id')]
final class MissingErasureRegistration {}
