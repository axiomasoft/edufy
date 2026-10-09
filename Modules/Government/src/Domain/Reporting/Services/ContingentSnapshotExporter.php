<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use Government\Infrastructure\Composition\GovernmentAdmission;

use AzGuard\Contracts\PermissionResolverInterface;
use Government\Application\Ministry\MinistryContextRunner;
use Government\Authorization\GovPermission;
use Government\Contracts\MinistryJurisdiction;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Identity\Domain\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ContingentSnapshotExporter
{
    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private MinistryJurisdiction|\Closure|null $jurisdiction = null,
        private MinistryContextRunner|\Closure|null $context = null,
        private PermissionResolverInterface|\Closure|null $permissions = null,
        private AuditPort|\Closure|null $audit = null,
        private PayloadSchemaValidator|\Closure|null $payloadValidator = null,
    ) {
        GovernmentAdmission::require('government.contingent.export');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function exportRows(string $schoolId, string $officialUserId, string $ministryId): array
    {
        GovernmentAdmission::require('government.contingent.export');
        $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: function () use ($schoolId, $rolloutDate, $officialUserId, $ministryId): array {
                if (! $this->jurisdiction->isSchoolUnderMinistry(ministryId: $ministryId, schoolId: $schoolId)) {
                    throw new AuthorizationException('School is outside ministry jurisdiction.');
                }

                /** @var list<array<string, mixed>> $authorizedRows */
                $authorizedRows = $this->context->runForMinistry(userId: $officialUserId, ministryId: $ministryId, operation: function () use ($schoolId, $rolloutDate, $officialUserId, $ministryId): array {
                    $user = User::query()->findOrFail($officialUserId);
                    if (! $this->permissions->forUser(user: $user, panelId: 'gov')->grants('gov.'.GovPermission::SchoolsDashboardView->value)) {
                        throw new AuthorizationException('Ministry export permission required.');
                    }

                    /** @var list<array<string, mixed>> $auditedRows */
                    $auditedRows = $this->audit->sensitiveRead(record: new AuditRecord(
                        action: 'gov.contingent_snapshot.export', actorId: $officialUserId,
                        actorRole: $user->is_platform_admin ? 'platform_admin' : 'ministry_official',
                        panel: 'gov', schoolId: $schoolId, accessKind: 'read',
                        objectType: 'gov_school_contingent_snapshots', objectId: $schoolId,
                        scopeType: 'ministry', scopeId: $ministryId,
                    ), read: function () use ($schoolId, $rolloutDate, $ministryId): array {
                        $snapshotModel = new GovSchoolContingentSnapshot;

                        return array_values(GovSchoolContingentSnapshot::query()
                            ->where(column: $snapshotModel->qualifyColumn('school_id'), operator: '=', value: $schoolId)
                            ->where(column: $snapshotModel->qualifyColumn('ministry_id'), operator: '=', value: $ministryId)
                            ->orderBy($snapshotModel->qualifyColumn('snapshot_date'))
                            ->get()
                            ->filter(fn (GovSchoolContingentSnapshot $row): bool => $this->isExportable(row: $row, rolloutDate: $rolloutDate))
                            ->map(fn (GovSchoolContingentSnapshot $row): array => $this->serializeRow(row: $row))
                            ->all());
                    });

                    return $auditedRows;
                });

                return $authorizedRows;
            },
        );

        return $rows;
    }

    public function exportDocument(string $schoolId, string $officialUserId, string $ministryId): string
    {
        GovernmentAdmission::require('government.contingent.export');
        $rows = $this->exportRows(schoolId: $schoolId, officialUserId: $officialUserId, ministryId: $ministryId);
        $format = $this->platformString(key: 'gov.contingent_export_format');

        return match ($format) {
            'csv' => $this->toCsv(rows: $rows),
            default => json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        };
    }

    private function isExportable(GovSchoolContingentSnapshot $row, string $rolloutDate): bool
    {
        if ($row->is_backfill) {
            return false;
        }

        return $row->snapshot_date->toDateString() >= $rolloutDate;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRow(GovSchoolContingentSnapshot $row): array
    {
        return [
            'school_id' => $row->school_id,
            'ministry_id' => $row->ministry_id,
            'academic_year_id' => $row->academic_year_id,
            'form_regulation_ref' => $row->form_regulation_ref,
            'form_okud' => $row->form_okud,
            'reporting_year_label' => $row->reporting_year_label,
            'snapshot_date' => $row->snapshot_date->toDateString(),
            'submitted_at' => $row->submitted_at?->toIso8601String(),
            'students_total' => $row->students_total,
            'students_by_grade' => $row->students_by_grade,
            'admissions_count' => $row->admissions_count,
            'withdrawals_count' => $row->withdrawals_count,
            'graduates_count' => $row->graduates_count,
            'staff_total' => $row->staff_total,
            'gia_participants_count' => $row->gia_participants_count,
            'gia_passed_count' => $row->gia_passed_count,
            'certificates_issued_count' => $row->certificates_issued_count,
            'certificates_with_honors_count' => $row->certificates_with_honors_count,
            'staff_by_category' => $row->staff_by_category,
            'payload' => $this->payloadValidator->assertValid($row->payload ?? []),
            'payload_schema_version' => $row->payload_schema_version,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function toCsv(array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $headers = array_keys($rows[0]);
        $lines = [implode(',', $headers)];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (mixed $value): string => str_replace('"', '""', is_scalar($value) || $value === null ? (string) json_encode($value, JSON_THROW_ON_ERROR) : json_encode($value, JSON_THROW_ON_ERROR)),
                array_values($row),
            ));
        }

        return implode("\n", $lines);
    }

    private function platformString(string $key): string
    {
        $value = $this->tenant->runPlatform(
            fn (): mixed => $this->settings->resolve(key: $key),
        );
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Setting {$key} must be a non-empty string.");
        }

        return $value;
    }
}
