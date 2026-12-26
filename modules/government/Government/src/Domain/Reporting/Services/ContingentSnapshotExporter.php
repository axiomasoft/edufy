<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ministry\MinistryContextRunner;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Contracts\MinistryJurisdiction;
use Government\Domain\Authorization\GovPermission;
use Government\Domain\Models\GovAnnualMember;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ContingentSnapshotExporter
{
    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private MinistryJurisdiction|\Closure|null $jurisdiction = null,
        private MinistryContextRunner|\Closure|null $context = null,
        private MinistryAuthorization|\Closure|null $permissions = null,
        private AuditPort|\Closure|null $audit = null,
        private PayloadSchemaValidator|\Closure|null $payloadValidator = null,
    ) {
        RuntimeOwnerAdmission::requireFor('government.contingent.export', null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function exportRows(string $schoolId, string $officialUserId, string $ministryId, ?array $basisIds = null, bool $includeIds = false): array
    {
        RuntimeOwnerAdmission::requireFor('government.contingent.export', null);
        $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $rolloutDate, $officialUserId, $ministryId, $basisIds): array {
            if (! $this->jurisdiction()->isSchoolUnderMinistry(ministryId: $ministryId, schoolId: $schoolId)) {
                throw new AuthorizationException('School is outside ministry jurisdiction.');
            }

            /** @var list<array<string, mixed>> $authorizedRows */
            $authorizedRows = $this->context()->runForMinistry(userId: $officialUserId, ministryId: $ministryId, operation: function () use ($schoolId, $rolloutDate, $officialUserId, $ministryId, $basisIds): array {
                if (! $this->permissions()->grants(userId: $officialUserId, panelId: 'gov', permission: 'gov.'.GovPermission::SchoolsDashboardView->value)) {
                    throw new AuthorizationException('Ministry export permission required.');
                }

                /** @var list<array<string, mixed>> $auditedRows */
                $auditedRows = $this->audit()->sensitiveRead(record: new AuditRecord(
                    action: 'gov.contingent_snapshot.export', actorId: $officialUserId,
                    actorRole: $this->permissions()->isPlatformAdmin($officialUserId) ? 'platform_admin' : 'ministry_official',
                    panel: 'gov', schoolId: $schoolId, accessKind: 'read',
                    objectType: 'gov_school_contingent_snapshots', objectId: $schoolId,
                    scopeType: 'ministry', scopeId: $ministryId,
                ), read: function () use ($schoolId, $rolloutDate, $ministryId, $basisIds): array {
                    $snapshotModel = new GovSchoolContingentSnapshot;

                    return array_values(GovSchoolContingentSnapshot::query()
                        ->where(column: $snapshotModel->qualifyColumn('school_id'), operator: '=', value: $schoolId)
                        ->where(column: $snapshotModel->qualifyColumn('ministry_id'), operator: '=', value: $ministryId)
                        ->when($basisIds !== null, fn ($query) => $query->whereIn('id', $basisIds))
                        ->orderBy($snapshotModel->qualifyColumn('snapshot_date'))
                        ->orderBy('id')
                        ->get()
                        ->filter(fn (GovSchoolContingentSnapshot $row): bool => $this->isExportable(row: $row, rolloutDate: $rolloutDate))
                        ->filter(fn (GovSchoolContingentSnapshot $row): bool => $this->publishedManifest($schoolId, $row->id) !== null)
                        ->map(fn (GovSchoolContingentSnapshot $row): array => $this->serializeRow(row: $row) + ['_snapshot_id' => $row->id])
                        ->all());
                });

                return $auditedRows;
            });

            return $authorizedRows;
        });
        if ($rows === []) {
            throw new \LogicException('Annual report unavailable: no complete reconciled publication for this school.');
        }
        $this->assertStillAuthorized($schoolId, $officialUserId, $ministryId);
        if (! $this->isPublishedBasis($schoolId, array_column($rows, '_snapshot_id'))) {
            throw new \LogicException('Annual report publication/source status changed before disclosure.');
        }
        if (! $includeIds) {
            foreach ($rows as &$row) {
                unset($row['_snapshot_id']);
            }
            unset($row);
        }

        return $rows;
    }

    public function exportDocument(string $schoolId, string $officialUserId, string $ministryId): string
    {
        return $this->exportPackage($schoolId, $officialUserId, $ministryId)['bytes'];
    }

    /** Frozen snapshot identities plus reproducible bytes; never persist the bytes in Government. */
    public function exportPackage(string $schoolId, string $officialUserId, string $ministryId, ?array $basisIds = null, ?string $format = null): array
    {
        RuntimeOwnerAdmission::requireFor('government.contingent.export', null);
        $rows = $this->exportRows(schoolId: $schoolId, officialUserId: $officialUserId, ministryId: $ministryId, basisIds: $basisIds, includeIds: true);
        $ids = array_column($rows, '_snapshot_id');
        if ($basisIds !== null && $ids !== $basisIds) {
            throw new \LogicException('Export basis is no longer reproducible.');
        }
        foreach ($rows as &$row) {
            unset($row['_snapshot_id']);
        }
        unset($row);
        // The statutory form is closed while any period is incomplete or of unknown completeness.
        foreach ($rows as $row) {
            if (($row['completeness'] ?? null) !== 'complete'
                || ($row['source_provenance']['contingent_counts']['completeness'] ?? null) !== 'complete'
                || ($row['source_provenance']['report_counts']['completeness'] ?? null) !== 'complete') {
                throw new \LogicException('Contingent export is closed: a snapshot period is incomplete.');
            }
        }
        $format ??= $this->format();
        $document = match ($format) {
            'csv' => $this->toCsv(rows: $rows),
            default => json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        };
        // A long export is authorized again right before release; a transfer or a revoked grant that happened
        // while it was being built yields nothing (the authority is Government history, never the school projection).
        $this->assertStillAuthorized(schoolId: $schoolId, officialUserId: $officialUserId, ministryId: $ministryId);
        if (! $this->isPublishedBasis($schoolId, $ids)) {
            throw new \LogicException('Annual report publication/source status changed before release.');
        }

        return ['bytes' => $document, 'format' => $format, 'basis_ids' => $ids];
    }

    /** The export format setting ('csv' or 'json'). */
    public function format(): string
    {
        return $this->platformString(key: 'gov.contingent_export_format') === 'csv' ? 'csv' : 'json';
    }

    /**
     * Whether the account may receive this school's export now (jurisdiction now, ministry permission now).
     * Used by Files on every download through government.visibility.check.
     */
    public function isAuthorized(string $schoolId, string $officialUserId, string $ministryId): bool
    {
        try {
            $this->assertStillAuthorized(schoolId: $schoolId, officialUserId: $officialUserId, ministryId: $ministryId);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** Frozen Files exports require a current complete report basis as well as current account authority. */
    public function isPublishedBasis(string $schoolId, array $ids): bool
    {
        try {
            if ($ids === []) {
                return false;
            }

            return $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $ids): bool {
                foreach ($ids as $id) {
                    if ($this->publishedManifest($schoolId, $id) === null) {
                        return false;
                    }
                }

                return true;
            });
        } catch (\Throwable) {
            return false;
        }
    }

    private function publishedManifest(string $schoolId, string $snapshotId): ?array
    {
        $row = GovAnnualMember::query()->from('gov_annual_members as m')->join('gov_annual_publications as p', 'p.generation_id', '=', 'm.generation_id')
            ->join('gov_annual_runs as r', 'r.generation_id', '=', 'm.generation_id')
            ->join('gov_projection_generations as g', 'g.id', '=', 'm.generation_id')
            ->where('m.school_id', $schoolId)->where('m.snapshot_id', $snapshotId)
            ->where('g.kind', 'annual_contingent')->where('g.status', 'complete')->where('r.phase', 'published')
            ->whereNotNull('r.receipt')->first(['r.manifest']);
        if ($row === null) {
            return null;
        }
        $manifest = json_decode($row->manifest, true, flags: JSON_THROW_ON_ERROR);
        app(AnnualReportSource::class)->assertCurrent($manifest);

        return $manifest;
    }

    private function assertStillAuthorized(string $schoolId, string $officialUserId, string $ministryId): void
    {
        $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $officialUserId, $ministryId): void {
            if (! $this->jurisdiction()->isSchoolUnderMinistry(ministryId: $ministryId, schoolId: $schoolId)) {
                throw new AuthorizationException('School left the ministry jurisdiction before the export was released.');
            }
            $this->context()->runForMinistry(userId: $officialUserId, ministryId: $ministryId, operation: function () use ($officialUserId): void {
                if (! $this->permissions()->grants(userId: $officialUserId, panelId: 'gov', permission: 'gov.'.GovPermission::SchoolsDashboardView->value)) {
                    throw new AuthorizationException('Ministry export permission was revoked before release.');
                }
            });
        });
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
            'completeness' => $row->completeness,
            'source_provenance' => $row->source_provenance,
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
            'payload' => $this->payloadValidator()->assertValid($row->payload ?? []),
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
        $value = $this->tenant()->runFor(TenantKey::platform(),
            fn (): mixed => $this->settings()->resolve(key: $key),
        );
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Setting {$key} must be a non-empty string.");
        }

        return $value;
    }

    private function settings(): SettingsPort
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class);
    }

    private function tenant(): TenantContext
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
    }

    private function jurisdiction(): MinistryJurisdiction
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->jurisdiction, MinistryJurisdiction::class);
    }

    private function context(): MinistryContextRunner
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->context, MinistryContextRunner::class);
    }

    private function permissions(): MinistryAuthorization
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->permissions, MinistryAuthorization::class);
    }

    private function audit(): AuditPort
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class);
    }

    private function payloadValidator(): PayloadSchemaValidator
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->payloadValidator, PayloadSchemaValidator::class);
    }
}
