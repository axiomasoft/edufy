<?php

declare(strict_types=1);

use Contingent\ContingentServiceProvider;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use SchoolOrg\Application\Onboarding\BillingProfileRevisionConflictException;
use SchoolOrg\Application\Onboarding\UpdateSchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolBillingMode as Mode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind as Kind;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\OutboxEvent;
use SchoolOrg\Tests\Support\ParentLinks;

uses(ServiceTestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // The application suite boots SchoolOrg alone. These wire cases also exercise Contingent.
    if (! app()->getProvider(ContingentServiceProvider::class)) {
        app()->register(ContingentServiceProvider::class);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }
    config()->set('school.wire.credentials', array_map(static fn (string $caller): array => [
        'caller' => $caller,
        'sha256' => hash('sha256', schoolBillingBearer($caller)),
        'testing' => true,
        'operations' => ['school.billing_profile.read', 'school.structure.read', 'school.actor_context.resolve', 'school.tenants.read'],
    ], ['commerce', 'public', 'admin']));
    app()->forgetInstance(WireKernel::class);
});

it('rejects incompatible classified rows in PostgreSQL', function (string $kind, string $mode): void {
    $schoolId = School::factory()->create()->id;

    try {
        DB::transaction(fn () => DB::table('org_schools')->where('id', $schoolId)->update([
            'billing_classification_status' => 'classified',
            'ownership_kind' => $kind,
            'billing_mode' => $mode,
            'billing_profile_classified_at' => DB::raw('clock_timestamp()'),
        ]));
        $this->fail('PostgreSQL accepted an incompatible billing profile.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0])->toBe('23514')
            ->and($error->getMessage())->toContain('org_schools_ownership_billing_consistency');
    }
})->with([
    'private delegated (S6)' => ['private', 'ministry_delegated'],
    'public municipal self-pay' => ['public_municipal', 'self_pay'],
]);

it('classifies a pending school, rejects stale writes and publishes its revisions atomically', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_30_000010_add_ownership_and_billing_mode_to_org_schools.php';
    $migration->down();
    $school = School::factory()->create();
    $migration->up();
    $school->refresh();
    expect($school->billing_classification_status)->toBe('pending_classification')
        ->and($school->ownership_kind)->toBeNull()
        ->and($school->billing_mode)->toBeNull()
        ->and($school->billing_profile_classified_at)->toBeNull()
        ->and($school->billing_profile_revision)->toBe(1);

    $update = app(UpdateSchoolBillingMode::class);
    $actorId = (string) Str::uuid7();
    $first = $update->execute($school->id, Kind::PublicMunicipal, Mode::DelegatedPlusTopup, $actorId, 1);
    $latest = $update->execute($school->id, Kind::Private, Mode::SelfPay, $actorId, 2);
    expect($first->billing_classification_status)->toBe('classified')
        ->and($first->billing_profile_revision)->toBe(2)
        ->and($first->billing_profile_classified_at)->not->toBeNull()
        ->and($latest->billing_profile_revision)->toBe(3)
        ->and($latest->ownership_kind)->toBe(Kind::Private)
        ->and($latest->billing_mode)->toBe(Mode::SelfPay);

    expect(fn () => $update->execute($school->id, Kind::Autonomous, Mode::SelfPay, $actorId, 2))
        ->toThrow(BillingProfileRevisionConflictException::class);
    expect(fn () => $update->execute($school->id, Kind::Autonomous, Mode::SelfPay, 'invalid-actor-id', 3))
        ->toThrow(LogicException::class);
    expect($school->refresh()->billing_profile_revision)->toBe(3)
        ->and($school->ownership_kind)->toBe(Kind::Private);

    $events = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => OutboxEvent::query()
        ->where('origin_scope_id', $school->id)->where('name', 'school.billing_profile.changed')->orderBy('aggregate_revision')->get());
    expect($events->pluck('aggregate_revision')->all())->toBe([2, 3])
        ->and($events->pluck('schema_version')->all())->toBe([1, 1])
        ->and($events[0]->payload['previous_ownership_kind'])->toBeNull()
        ->and($events[0]->payload['previous_billing_mode'])->toBeNull()
        ->and($events[1]->payload['previous_ownership_kind'])->toBe('public_municipal')
        ->and($events[1]->payload['previous_billing_mode'])->toBe('delegated_plus_topup')
        ->and($events[1]->payload['changed_by'])->toBe($actorId);

    $validator = new SchemaValidator(schoolBillingContractsDir());
    foreach ($events as $event) {
        $envelope = [
            'event_id' => $event->id,
            'name' => $event->name,
            'version' => $event->schema_version,
            'producer' => $event->owner_module,
            'occurred_at' => $event->occurred_at->toISOString(),
            'correlation_id' => null,
            'causation_id' => null,
            'scope' => ['type' => $event->origin_scope_type, 'owner' => 'school', 'id' => $event->origin_scope_id, 'purpose' => 'event.delivery'],
            'aggregate_id' => $event->aggregate_id,
            'revision' => $event->aggregate_revision,
            'payload' => $event->payload,
        ];
        expect($event->payload['billing_profile_revision'])->toBe($event->aggregate_revision)
            ->and($validator->validate($envelope, SchemaValidator::BASE.'school/events/school.billing_profile.changed/v1.schema.json'))->toBe([]);
    }
});

it('backfills an explicit mapping once and preserves a classified revision on retries', function (): void {
    $school = School::factory()->create();
    $actor = (string) Str::uuid7();
    $path = storage_path('billing-profile-mapping.csv');
    file_put_contents($path, "school_id,ownership_kind,billing_mode,actor_id\n{$school->id},private,self_pay,{$actor}\n");

    try {
        $this->artisan('school:classify-billing-profiles', ['mapping' => $path])->assertSuccessful();
        $this->artisan('school:classify-billing-profiles', ['mapping' => $path])->assertSuccessful();
    } finally {
        unlink($path);
    }

    expect($school->refresh()->billing_profile_revision)->toBe(2)
        ->and($school->ownership_kind)->toBe(Kind::Private)
        ->and($school->billing_mode)->toBe(Mode::SelfPay);
});

it('reads a billing profile only for permitted callers and matching scope', function (): void {
    $school = School::factory()->create();
    $payload = ['school_id' => $school->id];
    $path = '/internal/v1/billing-profile/read';
    $purpose = 'billing_profile.read';
    $result = schoolBillingWire($path, $payload, $school->id, $purpose)->assertOk();

    $result->assertExactJson([
        'operation_id' => $result->json('operation_id'), 'status' => 'done', 'revision' => null,
        'data' => ['result' => [
            'school_id' => $school->id, 'billing_classification_status' => 'pending_classification',
            'ownership_kind' => null, 'billing_mode' => null, 'billing_profile_revision' => 1,
            'billing_profile_classified_at' => null, 'is_active' => true,
            'ministry_id' => null, 'region_id' => null, 'network_id' => null,
        ]],
    ]);
    schoolBillingWire($path, $payload, $school->id, $purpose, caller: 'public')->assertForbidden();
    schoolBillingWire($path, $payload, (string) Str::uuid7(), $purpose)->assertForbidden();
    schoolBillingWire($path, $payload, $school->id, 'tenants.read')->assertForbidden();
    schoolBillingWire($path, $payload, $school->id, $purpose, owner: 'identity')->assertForbidden();
    schoolBillingWire($path, $payload, null, $purpose)->assertForbidden();
    schoolBillingWire($path, $payload, null, $purpose, caller: 'admin')->assertOk();
    schoolBillingWire('/internal/v1/tenants/read', ['limit' => 1, 'after_id' => null], null, 'tenants.read')->assertForbidden();
});

it('resolves the real student and teacher permission roles for the scoped school', function (): void {
    ParentLinks::current();
    $school = School::factory()->create();
    $student = (string) Str::uuid7();
    $teacher = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $teacher): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $student]);
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $teacher, 'position' => 'teacher', 'is_active' => true]);
    });

    foreach (['student' => $student, 'teacher' => $teacher] as $role => $actor) {
        $response = schoolBillingWire('/internal/v1/actor-context/resolve', [
            'actor_id' => $actor, 'school_id' => $school->id, 'purpose' => 'authorization',
            'permissions' => ['app.ai.lesson.use', 'app.vaulter.ai.use'],
        ], $school->id, 'actor_context.resolve')->assertOk();

        expect($response->json('data.result.roles'))->toBe([
            ['permission' => 'app.ai.lesson.use', 'role' => $role],
            ['permission' => 'app.vaulter.ai.use', 'role' => $role === 'teacher' ? 'teacher' : null],
        ]);
    }
});

it('keeps the structure response valid for the strict N−1 school schema and exposes billing fields on opt-in', function (): void {
    $school = School::factory()->create();
    $classified = app(UpdateSchoolBillingMode::class)->execute($school->id, Kind::Private, Mode::SelfPay, (string) Str::uuid7());
    $path = '/internal/v1/structure/read';
    $payload = ['school_id' => $school->id, 'include' => ['school']];
    $legacy = schoolBillingWire($path, $payload, $school->id, 'structure.read')->assertOk();
    $uri = 'school/http/v1/structure.read.response.schema.json';

    $baseline = json_decode(file_get_contents(schoolBillingContractsDir().'/'.$uri), true, flags: JSON_THROW_ON_ERROR);
    // The untouched parts of the N−1 schema are shared. Freeze the closed school object from N−1.
    $baseline['properties']['data']['properties']['result']['properties']['school']['oneOf'][1] = [
        'type' => 'object',
        'required' => ['id', 'timezone', 'is_active', 'country_id', 'region_id'],
        'properties' => [
            'id' => ['type' => 'string', 'format' => 'uuid'],
            'timezone' => ['type' => 'string'],
            'is_active' => ['type' => 'boolean'],
            'country_id' => ['type' => ['string', 'null'], 'format' => 'uuid'],
            'region_id' => ['type' => ['string', 'null'], 'format' => 'uuid'],
        ],
        'additionalProperties' => false,
    ];
    $validator = new Validator;
    $validator->resolver()->registerPrefix(SchemaValidator::BASE, schoolBillingContractsDir().'/');
    expect($validator->validate(Helper::toJSON($legacy->json()), json_encode($baseline, JSON_THROW_ON_ERROR))->isValid())->toBeTrue();

    $expanded = schoolBillingWire($path, $payload, $school->id, 'structure.read.billing_profile')->assertOk();
    $expanded->assertJsonPath('data.result.school.billing_classification_status', 'classified')
        ->assertJsonPath('data.result.school.ownership_kind', 'private')
        ->assertJsonPath('data.result.school.billing_mode', 'self_pay')
        ->assertJsonPath('data.result.school.billing_profile_revision', 2)
        ->assertJsonPath('data.result.school.billing_profile_classified_at', $classified->billing_profile_classified_at->toISOString());
    expect((new SchemaValidator(schoolBillingContractsDir()))->validate($expanded->json(), SchemaValidator::BASE.$uri))->toBe([]);
});

function schoolBillingBearer(string $caller): string
{
    return 'school-billing-profile-test-bearer-'.$caller;
}

function schoolBillingWire(
    string $path,
    array $payload,
    ?string $scopeId,
    string $purpose,
    string $caller = 'commerce',
    string $owner = 'school',
): TestResponse {
    return test()->withToken(schoolBillingBearer($caller))->postJson($path, [
        'operation_id' => (string) Str::uuid7(),
        'correlation_id' => (string) Str::uuid7(),
        'causation_id' => null,
        'actor_credential' => null,
        'scope' => ['type' => $scopeId === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $scopeId, 'purpose' => $purpose],
        'payload' => $payload,
    ]);
}

function schoolBillingContractsDir(): string
{
    return rtrim(getenv('EDUFY_WIRE_CONTRACTS') ?: dirname(base_path(), 2).'/contracts', '/');
}
