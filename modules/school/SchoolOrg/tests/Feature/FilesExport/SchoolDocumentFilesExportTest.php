<?php

declare(strict_types=1);

use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Application\FilesExport\ExportSchoolReportVersionToFiles;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesExportPort;
use SchoolOrg\Tests\Support\SyntheticP11SchoolFilesWitnesses;

beforeEach(function (): void {
    while (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        \Illuminate\Support\Facades\DB::commit();
    }
});

afterEach(function (): void {
    while (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        \Illuminate\Support\Facades\DB::rollBack();
    }
    \Illuminate\Support\Facades\DB::beginTransaction();
});

it('guards school report export against SQL transactions and keeps unbound bytes private when bind fails', function (): void {
    $schoolId = '01950000-0000-7000-8000-000000001100';
    $service = app(ExportSchoolReportVersionToFiles::class);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000001101',
        'school_id' => $schoolId,
        'document_id' => '01950000-0000-7000-8000-000000001102',
        'approved_version_id' => '01950000-0000-7000-8000-000000001103',
        'document_revision' => 1,
        'report_export_authorized' => true,
        'policy_approved' => true,
        'confirmable' => true,
        'export_confirmed' => true,
        'document_hash' => str_repeat('a', 64),
        'source_hash' => str_repeat('b', 64),
        'audience_hash' => str_repeat('c', 64),
        'bytes_sha256' => str_repeat('d', 64),
    ];

    expect(fn () => DB::transaction(fn () => $service->export($command)))
        ->toThrow(DomainException::class, 'must not run inside an active SQL transaction');

    expect(fn () => $service->export($command))
        ->toThrow(CapabilityUnavailable::class, 'school_files_visibility_status_protocol_unavailable');

    $witness = new SyntheticP11SchoolFilesWitnesses;
    app()->instance(SchoolReportFilesExportPort::class, $witness);
    app()->forgetInstance(ExportSchoolReportVersionToFiles::class);

    $failedBind = app(ExportSchoolReportVersionToFiles::class)->export($command + [
        'simulate_bind_failure' => true,
    ]);

    expect($failedBind->status)->toBe('rejected')
        ->and($failedBind->disclosureAllowed)->toBeFalse()
        ->and($failedBind->approvedVersionId)->toBe('01950000-0000-7000-8000-000000001103');
});
