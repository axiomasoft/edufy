<?php

declare(strict_types=1);

use Contingent\Application\FilesExport\QualifyContingentExportFileAuthority;
use Contingent\Contracts\FilesExport\ContingentExportFilesPort;
use Contingent\Tests\Support\SyntheticP11ContingentFilesWitnesses;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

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

it('recovers contingent export to ready with preserved frozen basis and rejects vetting status substitution', function (): void {
    $schoolId = '01950000-0000-7000-8000-000000002300';

    $witness = new SyntheticP11ContingentFilesWitnesses;
    app()->instance(ContingentExportFilesPort::class, $witness);
    app()->forgetInstance(QualifyContingentExportFileAuthority::class);

    $service = app(QualifyContingentExportFileAuthority::class);

    $initial = $service->publish([
        'export_id' => '01950000-0000-7000-8000-000000002301',
        'school_id' => $schoolId,
        'ministry_id' => '01950000-0000-7000-8000-000000002302',
        'operation_id' => '01950000-0000-7000-8000-000000002303',
        'file_id' => '01950000-0000-7000-8000-000000002304',
        'ministry_jurisdiction_verified' => true,
        'permission' => 'gov.schools.dashboard.view',
        'source_universe_complete' => true,
        'sha256' => str_repeat('1', 64),
        'frozen_basis_hash' => str_repeat('2', 64),
        'lease_token' => 'lease-a',
        'simulated_phase' => 'attach',
        'simulated_outcome' => 'unknown',
    ]);

    expect(fn () => $service->recover([
        'export_id' => $initial->exportId,
        'authority_rechecked' => true,
        'frozen_basis_hash' => str_repeat('9', 64),
    ]))->toThrow(DomainException::class, 'cannot silently mutate a frozen contingent export request');

    expect(fn () => $service->recover([
        'export_id' => $initial->exportId,
        'authority_rechecked' => true,
        'substitute_status_endpoint' => 'ministry_staff_verification',
    ]))->toThrow(DomainException::class, 'Ministry-staff vetting prepared-status query cannot certify contingent export recovery');

    $recovered = $service->recover([
        'export_id' => $initial->exportId,
        'authority_rechecked' => true,
        'lease_token' => 'lease-b',
        'takeover_authorized' => true,
    ]);

    expect($recovered->phase)->toBe('ready')
        ->and($recovered->outcome)->toBe('applied')
        ->and($recovered->fileId)->toBe($initial->fileId)
        ->and($recovered->requestHash)->toBe($initial->requestHash);
});
