<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesExportPort;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesReceipt;

final readonly class UnavailableSchoolReportFilesExport implements SchoolReportFilesExportPort
{
    public function exportApprovedReportVersion(array $command): SchoolReportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('School report Files export must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'school.files.report_export',
            'files',
            'school_files_visibility_status_protocol_unavailable',
        );
    }

    public function reconcileReportExport(array $query): SchoolReportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('School report Files reconciliation must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'school.files.report_reconcile',
            'files',
            'school_files_visibility_status_protocol_unavailable',
        );
    }
}
