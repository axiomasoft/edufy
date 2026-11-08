<?php

declare(strict_types=1);

use Contingent\Application\FilesExport\QualifyContingentExportFileAuthority;
use Contingent\Infrastructure\Unavailable\Domain\UnavailableContingentExportFiles;
use Contingent\Tests\Support\SyntheticP11ContingentFilesWitnesses;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed when contingent export file authority protocol is unavailable', function (): void {
    $service = new QualifyContingentExportFileAuthority(new UnavailableContingentExportFiles);

    expect(fn () => $service->publish([
        'export_id' => '01950000-0000-7000-8000-000000002001',
        'school_id' => '01950000-0000-7000-8000-000000002002',
        'ministry_id' => '01950000-0000-7000-8000-000000002003',
        'operation_id' => '01950000-0000-7000-8000-000000002004',
        'ministry_jurisdiction_verified' => true,
        'permission' => 'gov.schools.dashboard.view',
        'source_universe_complete' => true,
        'sha256' => str_repeat('a', 64),
        'frozen_basis_hash' => str_repeat('b', 64),
    ]))->toThrow(CapabilityUnavailable::class, 'contingent_export_file_authority_protocol_unavailable');
});

it('qualifies contingent export authority (H04) separately from local StudentFile and SchoolOrg reports', function (): void {
    $witness = new SyntheticP11ContingentFilesWitnesses;
    $service = new QualifyContingentExportFileAuthority($witness);

    $command = [
        'export_id' => '01950000-0000-7000-8000-000000002010',
        'school_id' => '01950000-0000-7000-8000-000000002011',
        'ministry_id' => '01950000-0000-7000-8000-000000002012',
        'operation_id' => '01950000-0000-7000-8000-000000002013',
        'file_id' => '01950000-0000-7000-8000-000000002014',
        'ministry_jurisdiction_verified' => true,
        'permission' => 'gov.schools.dashboard.view',
        'source_universe_complete' => true,
        'sha256' => str_repeat('a', 64),
        'frozen_basis_hash' => str_repeat('b', 64),
        'requester_id' => 'gov-actor-1',
    ];

    $receipt = $service->publish($command);
    expect($receipt->phase)->toBe('ready')
        ->and($receipt->outcome)->toBe('applied')
        ->and($receipt->mayBind)->toBeTrue()
        ->and($receipt->mayDownload)->toBeTrue()
        ->and($receipt->witnessKind)->toBe(SyntheticP11ContingentFilesWitnesses::WITNESS_KIND);

    expect(fn () => $service->publish(array_replace($command, [
        'export_kind' => 'school_class_term_attendance_version',
    ])))->toThrow(DomainException::class, 'cannot substitute for statutory contingent export');

    expect(fn () => $service->publish(array_replace($command, [
        'source_universe_complete' => false,
    ])))->toThrow(DomainException::class, 'Incomplete or backfill-filtered snapshot provenance refuses statutory export');
});
