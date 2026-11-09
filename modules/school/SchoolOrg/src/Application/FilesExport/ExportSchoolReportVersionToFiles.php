<?php

declare(strict_types=1);

namespace SchoolOrg\Application\FilesExport;

use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesExportPort;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesReceipt;

final readonly class ExportSchoolReportVersionToFiles
{
    public function __construct(
        private SchoolReportFilesExportPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $command
     */
    public function export(array $command): SchoolReportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('School report Files export must not run inside an active SQL transaction.');
        }

        if (($command['report_export_authorized'] ?? false) !== true) {
            throw new DomainException('Current report export authority is required before sensitive persistence, rendering, or Files IO.');
        }

        $grantKind = (string) ($command['authority_grant_kind'] ?? 'explicit_report_export_grant');
        if (in_array($grantKind, ['teacher_role', 'homeroom_role', 'roster_grant', 'parent_link_consent', 'k2_execute_role'], true)) {
            throw new DomainException("Grant kind [{$grantKind}] does not confer school report export authority.");
        }

        if (($command['policy_approved'] ?? false) !== true) {
            throw new DomainException('Approved processing, retention, subject-map, and audience policy is required before report export.');
        }

        if (($command['confirmable'] ?? true) === false || ($command['export_confirmed'] ?? false) !== true) {
            throw new DomainException('Diagnostic preview is nonconfirmable; export requires an approved version and explicit export confirmation.');
        }

        if (($command['contains_student_names'] ?? false) === true
            || ($command['contains_raw_transcript'] ?? false) === true
            || ($command['contains_rejected_ai_comments'] ?? false) === true) {
            throw new DomainException('School report v1 PDF forbids student names, raw transcripts, and rejected AI comments.');
        }

        $mediaType = (string) ($command['media_type'] ?? 'application/pdf');
        if ($mediaType !== 'application/pdf') {
            throw new InvalidArgumentException('School report v1 export requires application/pdf media type.');
        }

        $hashes = [
            'document_hash' => strtolower(trim((string) ($command['document_hash'] ?? ''))),
            'source_hash' => strtolower(trim((string) ($command['source_hash'] ?? ''))),
            'audience_hash' => strtolower(trim((string) ($command['audience_hash'] ?? ''))),
            'bytes_sha256' => strtolower(trim((string) ($command['bytes_sha256'] ?? ''))),
        ];

        foreach ($hashes as $name => $val) {
            if (preg_match('/\A[0-9a-f]{64}\z/', $val) !== 1) {
                throw new InvalidArgumentException("School report export requires a valid 64-hex [{$name}].");
            }
        }

        if (count(array_unique(array_values($hashes))) < 4) {
            throw new DomainException('Document JSON hash, source hash, audience hash, and PDF bytes SHA-256 must be distinct identities.');
        }

        return $this->port->exportApprovedReportVersion($command + $hashes);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function reconcile(array $query): SchoolReportFilesReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('School report Files reconciliation must not run inside an active SQL transaction.');
        }

        if (($query['current_principal_authorized'] ?? false) !== true) {
            throw new DomainException('Current principal authority is required before disclosing report export receipt or status.');
        }

        if (($query['audience'] ?? 'school_admin') === 'parent') {
            throw new DomainException('Parent access is absent in school report v1.');
        }

        if (($query['substitute_endpoint'] ?? null) === 'ministry_staff_verification') {
            throw new DomainException('Government ministry-staff vetting status cannot be substituted for school report reconciliation.');
        }

        return $this->port->reconcileReportExport($query);
    }
}
