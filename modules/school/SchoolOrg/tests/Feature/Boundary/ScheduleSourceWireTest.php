<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\SchoolPolicy;

uses(RefreshDatabase::class);

/** C3.1 producer boundary: school.schedule_source.* for the Clubs materializer — school-scoped reads, platform sweep. */
const SCHEDULE_BEARER = 'school-schedule-source-bearer-00001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'academy', 'sha256' => hash('sha256', SCHEDULE_BEARER), 'testing' => true,
        'operations' => ['school.schedule_source.calendar', 'school.schedule_source.active_school_ids', 'school.schedule_source.assert_rooms']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

function scheduleWire(string $path, string $op, string $type, ?string $scope, array $payload): TestResponse
{
    return test()->withToken(SCHEDULE_BEARER)->postJson('/internal/v1/schedule-source/'.$path, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $type, 'owner' => 'school', 'id' => $scope, 'purpose' => 'schedule_source.'.$op],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

it('serves the calendar of the scoped school only and the active-school sweep only in platform scope', function (): void {
    $school = School::factory()->create(['is_active' => true])->id;
    $other = School::factory()->create(['is_active' => true])->id;
    SchoolPolicy::forPlatform();
    SchoolPolicy::forSchool($school);
    SchoolPolicy::forSchool($other);
    foreach ([$school => 'holiday', $other => 'vacation'] as $id => $type) {
        app(TenantContext::class)->runFor(new TenantKey('school', $id), function () use ($id, $type): void {
            $year = AcademicYear::factory()->create(['school_id' => $id]);
            CalendarDay::factory()->createQuietly(['school_id' => $id, 'academic_year_id' => $year->id, 'date' => '2026-11-04', 'day_type' => $type]);
        });
    }

    $calendar = scheduleWire('calendar', 'calendar', 'school', $school, ['date' => '2026-11-04']);
    expect($calendar->status())->toBe(200, (string) $calendar->getContent())
        ->and($calendar->json('data.result'))->toBe([['type' => 'holiday', 'weekday' => null, 'grade' => null, 'class_id' => null]])
        ->and(scheduleWire('calendar', 'calendar', 'platform', null, ['date' => '2026-11-04'])->status())->toBe(403);

    $sweep = scheduleWire('active-school-ids', 'active_school_ids', 'platform', null, ['after_id' => null, 'limit' => 100]);
    expect($sweep->status())->toBe(200, (string) $sweep->getContent())
        ->and($sweep->json('data.result'))->toContain($school, $other)
        ->and(scheduleWire('active-school-ids', 'active_school_ids', 'school', $school, ['limit' => 100])->status())->toBe(403);

    $rooms = scheduleWire('assert-rooms', 'assert_rooms', 'school', $school, ['room_ids' => [(string) Str::uuid7()]]);
    expect($rooms->status())->toBe(422);
});
