<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Detectors\OverdueErasureDetector;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;
use Platform\Domain\Detectors\UnhandledRetentionDetector;
use Platform\Domain\Models\ErasureRequest;
use Platform\Tests\Support\CanonicalReferenceStub;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    CanonicalReferenceStub::install();
});

it('returns overdue erasure requests and missing personal-data registrations', function (): void {
    $now = CarbonImmutable::parse('2026-09-14 12:00:00 UTC');
    $subject = (string) Str::uuid();
    $actor = (string) Str::uuid();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($subject, $actor, $now): void {
        $request = ErasureRequest::factory()->create([
            'subject_user_id' => $subject,
            'requested_by' => $actor,
            'requested_at' => $now->subDays(31),
            'sla_due_at' => $now->subDay(),
        ]);

        expect(app(OverdueErasureDetector::class)->ids(at: $now))->toBe([$request->id])
            ->and(app(UncoveredPersonalDataDetector::class)->models([ErasureRequest::class, MissingErasureRegistration::class]))->toBe([MissingErasureRegistration::class]);
    });
});

it('returns expired platform rows if their retention policy is not registered', function (): void {
    $now = CarbonImmutable::parse('2026-09-14 12:00:00 UTC');
    $school = (string) Str::uuid();

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $now): void {
        $request = ErasureRequest::factory()->create([
            'school_id' => $school,
            'subject_user_id' => (string) Str::uuid(),
            'requested_by' => (string) Str::uuid(),
            'created_at' => $now->subDay(),
        ]);
        $registry = Mockery::mock(DataLifecycleRegistry::class);
        $registry->shouldReceive('policyFor')->with(ErasureRequest::class)->andThrow(new LogicException('missing'));

        expect((new UnhandledRetentionDetector(registry: $registry))->idsOlderThan(modelClass: ErasureRequest::class, before: $now))->toContain($request->id);
    });
});

#[PersonalData(subject: 'user_id')]
final class MissingErasureRegistration {}
