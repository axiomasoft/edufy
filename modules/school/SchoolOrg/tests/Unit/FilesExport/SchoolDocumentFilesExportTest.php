<?php

declare(strict_types=1);

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\FilesExport\ExportSchoolReportVersionToFiles;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolReportFilesExport;
use SchoolOrg\Tests\Support\SyntheticP11SchoolFilesWitnesses;

it('fails closed when school report Files export protocol is unavailable', function (): void {
    $service = new ExportSchoolReportVersionToFiles(new UnavailableSchoolReportFilesExport);

    expect(fn () => $service->export([
        'operation_id' => '01950000-0000-7000-8000-000000001001',
        'school_id' => '01950000-0000-7000-8000-000000001002',
        'document_id' => '01950000-0000-7000-8000-000000001003',
        'approved_version_id' => '01950000-0000-7000-8000-000000001004',
        'document_revision' => 1,
        'report_export_authorized' => true,
        'policy_approved' => true,
        'confirmable' => true,
        'export_confirmed' => true,
        'document_hash' => str_repeat('1', 64),
        'source_hash' => str_repeat('2', 64),
        'audience_hash' => str_repeat('3', 64),
        'bytes_sha256' => str_repeat('4', 64),
    ]))->toThrow(CapabilityUnavailable::class, 'school_files_visibility_status_protocol_unavailable');
});

it('exports approved SchoolOrg report version with distinct hashes and rejects role/consent substitutes or PII leakage', function (): void {
    $witness = new SyntheticP11SchoolFilesWitnesses;
    $service = new ExportSchoolReportVersionToFiles($witness);

    $valid = [
        'operation_id' => '01950000-0000-7000-8000-000000001010',
        'school_id' => '01950000-0000-7000-8000-000000001011',
        'document_id' => '01950000-0000-7000-8000-000000001012',
        'approved_version_id' => '01950000-0000-7000-8000-000000001013',
        'document_revision' => 2,
        'report_export_authorized' => true,
        'policy_approved' => true,
        'confirmable' => true,
        'export_confirmed' => true,
        'document_hash' => str_repeat('a', 64),
        'source_hash' => str_repeat('b', 64),
        'audience_hash' => str_repeat('c', 64),
        'bytes_sha256' => str_repeat('d', 64),
        'renderer_version' => 'pdf-renderer-v1',
    ];

    $receipt = $service->export($valid);
    expect($receipt->status)->toBe('applied')
        ->and($receipt->disclosureAllowed)->toBeTrue()
        ->and($receipt->witnessKind)->toBe(SyntheticP11SchoolFilesWitnesses::WITNESS_KIND);

    foreach (['teacher_role', 'homeroom_role', 'parent_link_consent', 'k2_execute_role'] as $invalidGrant) {
        expect(fn () => $service->export(array_replace($valid, [
            'operation_id' => '01950000-0000-7000-8000-000000001020',
            'authority_grant_kind' => $invalidGrant,
        ])))->toThrow(DomainException::class, 'does not confer school report export authority');
    }

    expect(fn () => $service->export(array_replace($valid, [
        'operation_id' => '01950000-0000-7000-8000-000000001021',
        'contains_student_names' => true,
    ])))->toThrow(DomainException::class, 'forbids student names');
});
