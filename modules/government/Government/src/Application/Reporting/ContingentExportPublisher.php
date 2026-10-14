<?php

declare(strict_types=1);

namespace Government\Application\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\Files\StoreGeneratedFile;
use Government\Domain\Models\GovContingentExport;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Government\Infrastructure\Composition\GovernmentAdmission;

/**
 * C2.2 item 5: the export document is built (authorized, audited, closed while incomplete), handed to Files and bound to
 * a gov_contingent_exports row. Government keeps no bytes; a download is decided by mayDownload() at that moment.
 */
final readonly class ContingentExportPublisher
{
    public function __construct(
        private ContingentSnapshotExporter|\Closure|null $exporter = null,
        private StoreGeneratedFile|\Closure|null $files = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {
        GovernmentAdmission::require('government.contingent.export');
    }

    public function publish(string $schoolId, string $officialUserId, string $ministryId, string $actorCredential): GovContingentExport
    {
        $exporter = GovernmentAdmission::resolve($this->exporter, ContingentSnapshotExporter::class);
        $document = $exporter->exportDocument(schoolId: $schoolId, officialUserId: $officialUserId, ministryId: $ministryId);
        $format = $exporter->format();
        $export = $this->inSchool($schoolId, fn (): GovContingentExport => GovContingentExport::query()->create([
            'school_id' => $schoolId, 'ministry_id' => $ministryId, 'requested_by' => $officialUserId,
            'format' => $format, 'sha256' => hash('sha256', $document), 'size_bytes' => strlen($document),
        ]));
        $fileId = GovernmentAdmission::resolve($this->files, StoreGeneratedFile::class)->store(
            schoolId: $schoolId, purpose: 'government.contingent_export',
            contentType: $format === 'csv' ? 'text/csv' : 'application/json', bytes: $document,
            attachableType: GovContingentExport::OBJECT_TYPE, attachableId: $export->id, actorCredential: $actorCredential,
        );
        $this->inSchool($schoolId, fn () => GovContingentExport::query()
            ->where($export->qualifyColumn('school_id'), $schoolId)->whereKey($export->id)->update(['file_id' => $fileId]));
        $export->file_id = $fileId;

        return $export;
    }

    /** Current authorization of the account for this export: jurisdiction now and the ministry permission now. */
    public function mayDownload(string $schoolId, string $exportId, string $accountId): bool
    {
        $export = $this->inSchool($schoolId, fn (): ?GovContingentExport => GovContingentExport::query()
            ->where((new GovContingentExport)->qualifyColumn('school_id'), $schoolId)->whereKey($exportId)->first());
        if (! $export instanceof GovContingentExport || $export->file_id === null) {
            return false;
        }

        return GovernmentAdmission::resolve($this->exporter, ContingentSnapshotExporter::class)
            ->isAuthorized(schoolId: $schoolId, officialUserId: $accountId, ministryId: $export->ministry_id);
    }

    private function inSchool(string $schoolId, \Closure $run): mixed
    {
        return GovernmentAdmission::resolve($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), $run);
    }
}
