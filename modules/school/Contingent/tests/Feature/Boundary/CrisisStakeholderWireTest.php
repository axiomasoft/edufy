<?php

declare(strict_types=1);

use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Contracts\CrisisStakeholderReader;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\ParentLinks;

uses(ServiceTestCase::class, RefreshDatabase::class);

const CRISIS_STAKEHOLDER_BEARER = 'school-crisis-stakeholder-test-secret-01';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'identity', 'sha256' => hash('sha256', CRISIS_STAKEHOLDER_BEARER), 'testing' => true,
        'operations' => ['school.crisis_stakeholder_reader.recipient_user_ids']]]);
    app()->forgetInstance(WireKernel::class);
    $this->school = School::factory()->create()->id;
    $this->student = (string) Str::uuid7();
    $this->parent = (string) Str::uuid7();
    $this->teacher = (string) Str::uuid7();
    $this->director = (string) Str::uuid7();
    ParentLinks::link($this->parent, $this->student);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $year = AcademicYear::factory()->create(['school_id' => $this->school]);
        $this->teacherStaff = SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->teacher, 'position' => 'Teacher'])->id;
        $this->directorStaff = SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->director, 'position' => 'Director'])->id;
        $class = SchoolClass::factory()->create(['school_id' => $this->school, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $this->teacherStaff]);
        StudentEnrollment::factory()->create(['school_id' => $this->school, 'class_id' => $class->id, 'student_id' => $this->student]);
    });
});

function crisisStakeholderWire(string $student, array $roles, ?string $school, string $owner = 'school'): TestResponse
{
    return test()->withToken(CRISIS_STAKEHOLDER_BEARER)->postJson('/internal/v1/crisis-stakeholder-reader/recipient-user-ids', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'crisis_stakeholders.read'],
        'reason' => null, 'payload' => ['student_id' => $student, 'roles' => $roles],
    ]);
}

it('serves the existing native recipients as ids only for an enrolled subject', function (): void {
    $roles = ['legal_representative', 'homeroom_teacher', 'director'];
    $native = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(CrisisStakeholderReader::class)->recipientUserIds($this->student, $roles));
    expect($native)->toBe([$this->parent, $this->teacher, $this->director]);
    $response = crisisStakeholderWire($this->student, $roles, $this->school);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result'))->toBe($native);
});

it('does not reveal parents or school staff through a foreign or unknown student reference', function (): void {
    $otherSchool = School::factory()->create()->id;
    $foreign = (string) Str::uuid7();
    ParentLinks::link((string) Str::uuid7(), $foreign);
    app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool), function () use ($otherSchool, $foreign): void {
        $year = AcademicYear::factory()->create(['school_id' => $otherSchool]);
        $class = SchoolClass::factory()->create(['school_id' => $otherSchool, 'academic_year_id' => $year->id]);
        StudentEnrollment::factory()->create(['school_id' => $otherSchool, 'class_id' => $class->id, 'student_id' => $foreign]);
    });
    foreach ([$foreign, (string) Str::uuid7()] as $student) {
        $response = crisisStakeholderWire($student, ['legal_representative', 'homeroom_teacher', 'director'], $this->school);
        expect($response->status())->toBe(200)->and($response->json('data.result'))->toBe([]);
    }
    expect(crisisStakeholderWire($this->student, ['legal_representative'], $otherSchool)->json('data.result'))->toBe([]);
});

it('excludes inactive staff and preserves the existing unique-recipient behavior', function (): void {
    expect(crisisStakeholderWire($this->student, ['director', 'director'], $this->school)->json('data.result'))->toBe([$this->director]);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => SchoolStaff::query()
        ->whereIn('id', [$this->teacherStaff, $this->directorStaff])->update(['is_active' => false, 'fired_at' => '2026-06-01']));
    expect(crisisStakeholderWire($this->student, ['homeroom_teacher', 'director'], $this->school)->json('data.result'))->toBe([])
        ->and(crisisStakeholderWire($this->student, ['unknown-role'], $this->school)->json('data.result'))->toBe([])
        ->and(crisisStakeholderWire($this->student, [], $this->school)->json('data.result'))->toBe([]);
});

it('rejects incompatible scopes and malformed subject or role payloads', function (): void {
    expect(crisisStakeholderWire($this->student, ['director'], null)->status())->toBe(403)
        ->and(crisisStakeholderWire($this->student, ['director'], $this->school, 'identity')->status())->toBe(403)
        ->and(crisisStakeholderWire('invalid', ['director'], $this->school)->status())->toBe(422)
        ->and(crisisStakeholderWire($this->student, [123], $this->school)->status())->toBe(422);
});

it('keeps legal-parent lookup unavailable when Identity does not answer', function (): void {
    $parents = Mockery::mock(ParentRelationshipReader::class);
    $parents->shouldReceive('studentIdsForParent')->andReturn([]);
    $parents->shouldReceive('parentsForStudents')->andThrow(new CapabilityUnavailable(
        'school.identity.parent_relationship_reader.parents_for_students', 'identity', 'test:unavailable',
    ));
    app()->instance(ParentRelationshipReader::class, $parents);
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(CrisisStakeholderReader::class)
        ->recipientUserIds($this->student, ['legal_representative'])))->toThrow(CapabilityUnavailable::class);
    expect(crisisStakeholderWire($this->student, ['legal_representative'], $this->school)->status())->toBe(503);
});

it('refuses a caller without the exact operation', function (): void {
    config()->set('school.wire.credentials.0.operations', []);
    expect(crisisStakeholderWire($this->student, ['director'], $this->school)->status())->toBe(403);
});

it('registers the active owner route', function (): void {
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/school/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $ops = array_values(array_filter($manifest['operations'], fn (array $op): bool => $op['id'] === 'school.crisis_stakeholder_reader.recipient_user_ids' && $op['status'] === 'active'));
    expect($ops)->toHaveCount(1);
    expect(app('router')->getRoutes()->match(Request::create($ops[0]['path'], $ops[0]['method']))->uri())->toBe(ltrim($ops[0]['path'], '/'));
});
