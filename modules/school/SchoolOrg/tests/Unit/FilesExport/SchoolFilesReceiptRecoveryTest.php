<?php

declare(strict_types=1);

use DomainException;
use SchoolOrg\Application\FilesExport\ExportSchoolReportVersionToFiles;
use SchoolOrg\Tests\Support\SyntheticP11SchoolFilesWitnesses;

it('reconciles lost-reply unknown school report export and blocks disclosure on reopen or parent audience', function (): void {
    $witness = new SyntheticP11SchoolFilesWitnesses;
    $service = new ExportSchoolReportVersionToFiles($witness);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000001201',
        'school_id' => '01950000-0000-7000-8000-000000001202',
        'document_id' => '01950000-0000-7000-8000-000000001203',
        'approved_version_id' => '01950000-0000-7000-8000-000000001204',
        'document_revision' => 1,
        'report_export_authorized' => true,
        'policy_approved' => true,
        'confirmable' => true,
        'export_confirmed' => true,
        'document_hash' => str_repeat('a', 64),
        'source_hash' => str_repeat('b', 64),
        'audience_hash' => str_repeat('c', 64),
        'bytes_sha256' => str_repeat('d', 64),
        'simulate_lost_reply' => true,
    ];

    $initial = $service->export($command);
    expect($initial->status)->toBe('unknown')
        ->and($initial->disclosureAllowed)->toBeFalse();

    $reconciled = $service->reconcile([
        'operation_id' => $command['operation_id'],
        'current_principal_authorized' => true,
        'issue_download' => true,
    ]);
    expect($reconciled->status)->toBe('applied')
        ->and($reconciled->disclosureAllowed)->toBeTrue()
        ->and($reconciled->disclosedAt)->not->toBeNull();

    $witness->markDocumentReopened($command['document_id']);
    $afterReopen = $service->reconcile([
        'operation_id' => $command['operation_id'],
        'current_principal_authorized' => true,
        'issue_download' => true,
    ]);
    expect($afterReopen->disclosureAllowed)->toBeFalse()
        ->and($afterReopen->disclosedAt)->toBeNull();

    expect(fn () => $service->reconcile([
        'operation_id' => $command['operation_id'],
        'current_principal_authorized' => true,
        'audience' => 'parent',
    ]))->toThrow(DomainException::class, 'Parent access is absent in school report v1');
});
