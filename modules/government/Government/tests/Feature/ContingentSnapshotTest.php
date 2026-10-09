<?php

declare(strict_types=1);

namespace Government\Tests\Feature;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\ContingentFormRevision;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

/** @return array{school: School, ministry: Ministry, year: AcademicYear, tenant: TenantContext} */
function contingentSnapshotFixture(): array
{
    $tenant = app(TenantContext::class);
    $school = $tenant->runPlatform(fn (): School => School::factory()->create());
    $ministry = $tenant->runPlatform(fn (): Ministry => Ministry::factory()->create());

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => SchoolMinistryHistory::factory()->create([
            'school_id' => $school->id,
            'ministry_id' => $ministry->id,
            'valid_from' => '2025-09-01',
            'valid_to' => null,
        ]),
    );

    $year = $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn (): AcademicYear => AcademicYear::factory()->create([
            'school_id' => $school->id,
            'name' => '2025/2026',
            'starts_on' => '2025-09-01',
            'ends_on' => '2027-08-31',
            'is_current' => true,
        ]),
    );

    return compact('school', 'ministry', 'year', 'tenant');
}

final class ContingentSnapshotTest extends TestCase
{
    use DatabaseMigrations;

    public function test_a_builds_an_annual_contingent_snapshot_idempotently(): void
    {
        $f = contingentSnapshotFixture();
        $builder = app(ContingentSnapshotBuilder::class);

        $first = $builder->buildAnnual(
            schoolId: $f['school']->id,
            snapshotDate: '2026-09-20',
            submittedAt: new DateTimeImmutable('2026-10-01T12:00:00Z'),
            ministryId: $f['ministry']->id,
        );

        $second = $builder->buildAnnual(
            schoolId: $f['school']->id,
            snapshotDate: '2026-09-20',
            submittedAt: new DateTimeImmutable('2026-10-10T12:00:00Z'),
            ministryId: $f['ministry']->id,
        );

        expect($second->id)->toBe($first->id)
            ->and($second->submitted_at?->toIso8601String())->toBe($first->submitted_at?->toIso8601String())
            ->and($f['tenant']->runForSchool(
                schoolId: $f['school']->id,
                operation: fn (): int => GovSchoolContingentSnapshot::query()
                    ->where(column: (new GovSchoolContingentSnapshot)->qualifyColumn('school_id'), operator: '=', value: $f['school']->id)
                    ->count(),
            ))->toBe(1);
    }

    public function test_b_rejects_payload_with_an_extra_property(): void
    {
        $validator = app(PayloadSchemaValidator::class);

        expect(fn () => $validator->assertValid(['unexpected_field' => 1]))
            ->toThrow(InvalidArgumentException::class);
    }

    public function test_c_rejects_payload_with_student_full_name(): void
    {
        $validator = app(PayloadSchemaValidator::class);

        expect(fn () => $validator->assertValid(['student_full_name' => 'Иванов Иван']))
            ->toThrow(InvalidArgumentException::class);
    }

    public function test_d_excludes_backfill_rows_from_export(): void
    {
        $f = contingentSnapshotFixture();
        $exporter = app(ContingentSnapshotExporter::class);

        $f['tenant']->runForSchool(
            schoolId: $f['school']->id,
            operation: function () use ($f): void {
                GovSchoolContingentSnapshot::query()->create([
                    'school_id' => $f['school']->id,
                    'ministry_id' => $f['ministry']->id,
                    'academic_year_id' => $f['year']->id,
                    'form_regulation_ref' => ContingentFormRevision::CURRENT_REGULATION,
                    'form_okud' => ContingentFormRevision::OKUD,
                    'reporting_year_label' => '2025/2026',
                    'snapshot_date' => '2026-09-20',
                    'students_total' => 10,
                    'students_by_grade' => ['5' => 10],
                    'payload' => [],
                    'payload_schema_version' => ContingentFormRevision::PAYLOAD_SCHEMA_VERSION,
                    'is_backfill' => false,
                ]);
                GovSchoolContingentSnapshot::query()->create([
                    'school_id' => $f['school']->id,
                    'ministry_id' => $f['ministry']->id,
                    'academic_year_id' => $f['year']->id,
                    'form_regulation_ref' => ContingentFormRevision::CURRENT_REGULATION,
                    'form_okud' => ContingentFormRevision::OKUD,
                    'reporting_year_label' => '2025/2026',
                    'snapshot_date' => '2026-09-21',
                    'students_total' => 10,
                    'students_by_grade' => ['5' => 10],
                    'payload' => [],
                    'payload_schema_version' => ContingentFormRevision::PAYLOAD_SCHEMA_VERSION,
                    'is_backfill' => true,
                ]);
            },
        );

        $official = User::factory()->create();
        MinistryStaff::factory()->create(['user_id' => $official->id, 'ministry_id' => $f['ministry']->id]);
        $rows = $exporter->exportRows(schoolId: $f['school']->id, officialUserId: $official->id, ministryId: $f['ministry']->id);

        expect($rows)->toHaveCount(1)
            ->and(collect($rows)->contains(fn (array $row): bool => ($row['snapshot_date'] ?? '') === '2026-09-21'))->toBeFalse();
    }

    public function test_e_stores_distinct_form_revisions_on_separate_snapshots(): void
    {
        $f = contingentSnapshotFixture();

        $current = $f['tenant']->runForSchool(
            schoolId: $f['school']->id,
            operation: fn (): GovSchoolContingentSnapshot => GovSchoolContingentSnapshot::query()->create([
                'school_id' => $f['school']->id,
                'ministry_id' => $f['ministry']->id,
                'academic_year_id' => $f['year']->id,
                'form_regulation_ref' => ContingentFormRevision::CURRENT_REGULATION,
                'form_okud' => ContingentFormRevision::OKUD,
                'reporting_year_label' => '2025/2026',
                'snapshot_date' => '2026-09-20',
                'students_total' => 1,
                'students_by_grade' => ['1' => 1],
                'payload' => [],
                'payload_schema_version' => ContingentFormRevision::PAYLOAD_SCHEMA_VERSION,
            ]),
        );
        $legacy = $f['tenant']->runForSchool(
            schoolId: $f['school']->id,
            operation: fn (): GovSchoolContingentSnapshot => GovSchoolContingentSnapshot::query()->create([
                'school_id' => $f['school']->id,
                'ministry_id' => $f['ministry']->id,
                'academic_year_id' => $f['year']->id,
                'form_regulation_ref' => ContingentFormRevision::LEGACY_REGULATION,
                'form_okud' => ContingentFormRevision::OKUD,
                'reporting_year_label' => '2024/2025',
                'snapshot_date' => '2025-09-20',
                'students_total' => 1,
                'students_by_grade' => ['1' => 1],
                'payload' => [],
                'payload_schema_version' => ContingentFormRevision::PAYLOAD_SCHEMA_VERSION,
            ]),
        );

        expect($current->form_regulation_ref)->not->toBe($legacy->form_regulation_ref)
            ->and($current->form_okud)->toBe('0609562');
    }

    public function test_f_keeps_snapshot_date_independent_from_submitted_at(): void
    {
        $f = contingentSnapshotFixture();
        $builder = app(ContingentSnapshotBuilder::class);

        $snapshot = $builder->buildAnnual(
            schoolId: $f['school']->id,
            snapshotDate: '2026-09-20',
            submittedAt: new DateTimeImmutable('2026-10-12T08:30:00Z'),
            ministryId: $f['ministry']->id,
        );

        expect($snapshot->snapshot_date->toDateString())->toBe('2026-09-20')
            ->and($snapshot->submitted_at?->format('Y-m-d'))->toBe('2026-10-12');
    }

    public function test_negative_ritual_additional_properties_true_fails_tests_b_and_c(): void
    {
        $path = base_path('modules/government/Government/src/Domain/Reporting/Schema/contingent_payload.schema.json');
        $original = file_get_contents($path);
        $this->assertIsString($original);
        expect($original)->not->toBeFalse();

        $mutated = str_replace('"additionalProperties": false', '"additionalProperties": true', $original);
        $loose = PayloadSchemaValidator::fromSchemaJson(schemaJson: $mutated, validator: new Validator);
        $strict = app(PayloadSchemaValidator::class);

        expect(fn () => $loose->assertValid(['unexpected_field' => 1]))->not->toThrow(InvalidArgumentException::class);
        expect(fn () => $strict->assertValid(['unexpected_field' => 1]))->toThrow(InvalidArgumentException::class);
        expect(fn () => $loose->assertValid(['student_full_name' => 'Иванов']))->toThrow(InvalidArgumentException::class);
    }
}
