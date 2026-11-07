<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts\FilesExport;

interface SchoolReportFilesExportPort
{
    /**
     * @param  array<string, mixed>  $command
     */
    public function exportApprovedReportVersion(array $command): SchoolReportFilesReceipt;

    /**
     * @param  array<string, mixed>  $query
     */
    public function reconcileReportExport(array $query): SchoolReportFilesReceipt;
}
