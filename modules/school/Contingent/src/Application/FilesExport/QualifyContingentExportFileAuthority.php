<?php

declare(strict_types=1);

namespace Contingent\Application\FilesExport;

use Contingent\Contracts\FilesExport\ContingentExportFilesPort;
use Contingent\Contracts\FilesExport\ContingentExportFilesReceipt;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class QualifyContingentExportFileAuthority
{
    public function __construct(
        private ContingentExportFilesPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $command
     */
    public function publish(array $command): ContingentExportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Contingent export Files publish must not run inside an active SQL transaction.');
        }

        if (($command['export_kind'] ?? 'government.contingent_export') !== 'government.contingent_export') {
            throw new DomainException('Local StudentFile DTO or SchoolOrg attendance report cannot substitute for statutory contingent export (H04).');
        }

        if (($command['ministry_jurisdiction_verified'] ?? false) !== true
            || ($command['permission'] ?? '') !== 'gov.schools.dashboard.view') {
            throw new DomainException('Contingent export requires current ministry jurisdiction and gov.schools.dashboard.view permission.');
        }

        if (($command['source_universe_complete'] ?? false) !== true) {
            throw new DomainException('Incomplete or backfill-filtered snapshot provenance refuses statutory export; empty rowset is not authoritative zero without H03.');
        }

        $sha256 = strtolower(trim((string) ($command['sha256'] ?? '')));
        $frozenBasisHash = strtolower(trim((string) ($command['frozen_basis_hash'] ?? '')));
        if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $frozenBasisHash) !== 1) {
            throw new InvalidArgumentException('Contingent export requires valid 64-hex sha256 and frozen_basis_hash.');
        }

        return $this->port->publishContingentExport($command + [
            'sha256' => $sha256,
            'frozen_basis_hash' => $frozenBasisHash,
        ]);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    public function recover(array $command): ContingentExportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Contingent export Files recovery must not run inside an active SQL transaction.');
        }

        if (($command['substitute_status_endpoint'] ?? null) === 'ministry_staff_verification') {
            throw new DomainException('Ministry-staff vetting prepared-status query cannot certify contingent export recovery.');
        }

        if (($command['authority_rechecked'] ?? false) !== true) {
            throw new DomainException('Recovery requires refreshing credentials and rechecking current ministry authority.');
        }

        return $this->port->recoverContingentExport($command);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{allowed: bool, purpose: string, phase: string, reason: string, witness_kind: ?string}
     */
    public function checkVisibility(array $query): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Contingent export visibility check must not run inside an active SQL transaction.');
        }

        return $this->port->verifyExportVisibility($query);
    }
}
