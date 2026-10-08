<?php

declare(strict_types=1);

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\Region;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('creates the six government carriers with their database constraints', function (): void {
    foreach ([
        'org_regions',
        'org_ministries',
        'org_school_ministry_history',
        'idt_ministry_staff',
        'gov_ministry_school_stats_daily',
        'gov_school_contingent_snapshots',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'org_school_ministry_history_range',
            'org_school_ministry_history_no_overlap',
            'idt_ministry_staff_active_revoked_sync',
            'gov_stats_k_anonymity',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(4);
});

it('links org_regions and org_ministries through deferred mutual foreign keys', function (): void {
    $region = Region::factory()->create();
    $ministry = Ministry::factory()->create(['region_id' => $region->id]);
    $region->update(['ministry_id' => $ministry->id]);

    expect($region->fresh()->ministry_id)->toBe($ministry->id)
        ->and($ministry->fresh()->region_id)->toBe($region->id);
});

it('adds ministry_id to org_schools without program_id in government migrations', function (): void {
    expect(Schema::hasColumn('org_schools', 'ministry_id'))->toBeTrue()
        ->and(Schema::hasColumn('org_schools', 'region_id'))->toBeTrue();

    $grep = (int) shell_exec("grep -c 'program_id' Modules/Government/database/migrations/*org_schools* 2>/dev/null || echo 0");

    expect($grep)->toBe(0);
});

it('keeps gov read-models off BelongsToSchool while history stays school-scoped', function (): void {
    expect(array_key_exists(BelongsToSchoolScope::class, (new GovMinistrySchoolStatsDaily)->getGlobalScopes()))->toBeFalse()
        ->and(array_key_exists(BelongsToSchoolScope::class, (new GovSchoolContingentSnapshot)->getGlobalScopes()))->toBeFalse()
        ->and(in_array(BelongsToSchool::class, class_uses_recursive(SchoolMinistryHistory::class), true))->toBeTrue();
});

it('rejects overlapping ministry history periods for the same school', function (): void {
    $school = School::factory()->create();
    $tenant = app(TenantContext::class);
    $history = $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn (): SchoolMinistryHistory => SchoolMinistryHistory::factory()->create([
            'school_id' => $school->id,
            'valid_from' => '2026-01-01',
            'valid_to' => '2026-06-01',
        ]),
    );

    expect(fn () => $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => SchoolMinistryHistory::factory()->create([
            'school_id' => $school->id,
            'ministry_id' => $history->ministry_id,
            'valid_from' => '2026-03-01',
            'valid_to' => null,
            'created_by' => $history->created_by,
        ]),
    ))->toThrow(QueryException::class);
});

it('rejects ministry staff rows that violate active and revoked sync', function (): void {
    expect(fn () => MinistryStaff::factory()->create(['is_active' => true, 'revoked_at' => '2026-01-01']))
        ->toThrow(QueryException::class);
});

it('rejects gov stats rows that violate k-anonymity check', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();
    $baseline = $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn (): GovMinistrySchoolStatsDaily => GovMinistrySchoolStatsDaily::factory()->create([
            'school_id' => $school->id,
            'ministry_id' => Ministry::factory()->create()->id,
        ]),
    );
    expect(fn () => $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => GovMinistrySchoolStatsDaily::query()->create([
            'ministry_id' => $baseline->ministry_id,
            'school_id' => $school->id,
            'date' => '2099-01-02',
            'students_active_count' => 3,
            'attendance_rate' => 0.9,
            'avg_mark' => 4.5,
            'classes_count' => 0,
            'staff_active_count' => 0,
        ]),
    ))->toThrow(QueryException::class);
});

it('SC-GOV-009 AC5 rejects active SQL rows without verification or expiry', function (string $missing): void {
    $v = MinistryStaffVerification::factory()->approved()->create();
    $row = ['id' => (string) Str::uuid7(), 'user_id' => $v->user_id, 'ministry_id' => $v->ministry_id,
        'is_active' => true, 'appointed_at' => today()->toDateString(), 'expires_at' => $v->requested_until->toDateString(), 'verification_id' => $v->id];
    $row[$missing] = null;
    expect(fn () => DB::transaction(fn () => DB::table('idt_ministry_staff')->insert($row)))->toThrow(QueryException::class);
})->with(['verification_id', 'expires_at', 'appointed_at']);

it('SC-GOV-009 rejects a mismatched verification pair and duplicate active history', function (): void {
    $m = MinistryStaff::factory()->create();
    $v = MinistryStaffVerification::factory()->approved()->create();
    $row = ['id' => (string) Str::uuid7(), 'user_id' => $m->user_id, 'ministry_id' => $m->ministry_id,
        'is_active' => true, 'appointed_at' => today()->toDateString(), 'expires_at' => $v->requested_until->toDateString(), 'verification_id' => $v->id];
    expect(fn () => DB::transaction(fn () => DB::table('idt_ministry_staff')->insert($row)))->toThrow(QueryException::class);
    $v = MinistryStaffVerification::factory()->approved()->create(['user_id' => $m->user_id, 'ministry_id' => $m->ministry_id]);
    $row['verification_id'] = $v->id;
    expect(fn () => DB::transaction(fn () => DB::table('idt_ministry_staff')->insert($row)))->toThrow(QueryException::class);
});

it('SC-GOV-009 prevents direct date mutation and duplicate nonterminal verification', function (): void {
    $m = MinistryStaff::factory()->create();
    expect(fn () => DB::transaction(fn () => DB::table('idt_ministry_staff')->where('id', $m->id)->update(['expires_at' => '2099-01-01'])))->toThrow(QueryException::class);
    $v = MinistryStaffVerification::factory()->create();
    expect(fn () => DB::transaction(fn () => MinistryStaffVerification::factory()->create(['user_id' => $v->user_id, 'ministry_id' => $v->ministry_id])))->toThrow(QueryException::class);
    expect(fn () => DB::table('idt_ministry_staff')->where('id', $m->id)->update(['is_active' => false, 'revoked_at' => today()->toDateString()]))->toThrow(LogicException::class);
    expect(fn () => DB::table('idt_ministry_staff_verifications')->where('id', $v->id)->update(['status' => 'approved']))->toThrow(LogicException::class);
});

it('SC-GOV-009 rejects active unapproved evidence at the transaction constraint boundary', function (): void {
    $v = MinistryStaffVerification::factory()->create();
    expect(fn () => DB::transaction(function () use ($v): void {
        DB::table('idt_ministry_staff')->insert(['id' => (string) Str::uuid7(),
            'user_id' => $v->user_id, 'ministry_id' => $v->ministry_id, 'verification_id' => $v->id,
            'is_active' => true, 'appointed_at' => today()->toDateString(), 'expires_at' => $v->requested_until->toDateString()]);
        DB::statement('SET CONSTRAINTS gov_staff_approved IMMEDIATE');
    }))->toThrow(QueryException::class);
});
