<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable\Domain;

use Contingent\Contracts\FilesExport\ContingentExportFilesPort;
use Contingent\Contracts\FilesExport\ContingentExportFilesReceipt;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

final readonly class UnavailableContingentExportFiles implements ContingentExportFilesPort
{
    public function publishContingentExport(array $command): ContingentExportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Contingent export Files publisher must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'school.contingent.files_export',
            'files',
            'contingent_export_file_authority_protocol_unavailable',
        );
    }

    public function recoverContingentExport(array $command): ContingentExportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Contingent export Files recovery must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'school.contingent.files_export_recovery',
            'files',
            'contingent_export_file_authority_protocol_unavailable',
        );
    }

    public function verifyExportVisibility(array $query): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Contingent export Files visibility must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'school.contingent.files_export_visibility',
            'files',
            'contingent_export_file_authority_protocol_unavailable',
        );
    }
}
