<?php

declare(strict_types=1);

use Contingent\Application\FilesExport\QualifyContingentExportFileAuthority;
use Contingent\Contracts\FilesExport\ContingentExportFilesPort;
use Contingent\Tests\Support\SyntheticP11ContingentFilesWitnesses;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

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

it('verifies exact file_<hex>.sha256_<hash> bind and download visibility and blocks pending attachment download', function (): void {
    $schoolId = '01950000-0000-7000-8000-000000002100';

    $witness = new SyntheticP11ContingentFilesWitnesses;
    app()->instance(ContingentExportFilesPort::class, $witness);
    app()->forgetInstance(QualifyContingentExportFileAuthority::class);

    $service = app(QualifyContingentExportFileAuthority::class);

    $command = [
        'export_id' => '01950000-0000-7000-8000-000000002101',
        'school_id' => $schoolId,
        'ministry_id' => '01950000-0000-7000-8000-000000002102',
        'operation_id' => '01950000-0000-7000-8000-000000002103',
        'file_id' => '01950000-0000-7000-8000-000000002104',
        'ministry_jurisdiction_verified' => true,
        'permission' => 'gov.schools.dashboard.view',
        'source_universe_complete' => true,
        'sha256' => str_repeat('c', 64),
        'frozen_basis_hash' => str_repeat('d', 64),
        'requester_id' => 'gov-actor-1',
        'simulated_phase' => 'attach',
        'simulated_outcome' => 'unknown',
    ];

    expect(fn () => DB::transaction(fn () => $service->publish($command)))
        ->toThrow(DomainException::class, 'must not run inside an active SQL transaction');

    $pending = $service->publish($command);
    expect($pending->mayBind)->toBeTrue()
        ->and($pending->mayDownload)->toBeFalse();

    $bindCheck = $service->checkVisibility([
        'export_id' => $pending->exportId,
        'action' => 'attach_file.attach',
        'file_id' => $pending->fileId,
        'sha256' => $pending->sha256,
        'requester_id' => 'gov-actor-1',
    ]);
    expect($bindCheck['allowed'])->toBeTrue()
        ->and($bindCheck['purpose'])->toContain('attach_file.attach.file_01950000000070008000000000002104.sha256_');

    $downloadCheck = $service->checkVisibility([
        'export_id' => $pending->exportId,
        'action' => 'downloads.authorize',
        'file_id' => $pending->fileId,
        'sha256' => $pending->sha256,
    ]);
    expect($downloadCheck['allowed'])->toBeFalse()
        ->and($downloadCheck['reason'])->toBe('pending_attachment_or_unready_export_denies_download');
});
