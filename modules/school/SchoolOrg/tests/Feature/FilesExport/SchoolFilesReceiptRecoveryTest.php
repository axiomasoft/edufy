<?php

declare(strict_types=1);

use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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

it('refuses renderer/audience mutation on same operation_id and rejects vetting status substitution in school tenant context', function (): void {
    $schoolId = '01950000-0000-7000-8000-000000001300';

    $witness = new SyntheticP11SchoolFilesWitnesses;
    app()->instance(SchoolReportFilesExportPort::class, $witness);
    app()->forgetInstance(ExportSchoolReportVersionToFiles::class);

    $service = app(ExportSchoolReportVersionToFiles::class);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000001301',
        'school_id' => $schoolId,
        'document_id' => '01950000-0000-7000-8000-000000001302',
        'approved_version_id' => '01950000-0000-7000-8000-000000001303',
        'document_revision' => 1,
        'report_export_authorized' => true,
        'policy_approved' => true,
        'confirmable' => true,
        'export_confirmed' => true,
        'document_hash' => str_repeat('a', 64),
        'source_hash' => str_repeat('b', 64),
        'audience_hash' => str_repeat('c', 64),
        'bytes_sha256' => str_repeat('d', 64),
        'renderer_version' => 'pdf-v1',
    ];

    $first = $service->export($command);
    $replay = $service->export($command);
    expect($replay->bindingId)->toBe($first->bindingId);

    expect(fn () => $service->export(array_replace($command, [
        'renderer_version' => 'pdf-v2',
    ])))->toThrow(DomainException::class, 'Changing renderer, format, bytes, or audience requires a new operation_id');

    expect(fn () => $service->reconcile([
        'operation_id' => $command['operation_id'],
        'current_principal_authorized' => true,
        'substitute_endpoint' => 'ministry_staff_verification',
    ]))->toThrow(DomainException::class, 'Government ministry-staff vetting status cannot be substituted');
});
