<?php

declare(strict_types=1);

use Contingent\Application\FilesExport\QualifyContingentExportFileAuthority;
use Contingent\Tests\Support\SyntheticP11ContingentFilesWitnesses;
use DomainException;

it('enforces lease fences against stale workers and distinguishes 404 expired bytes from network outage unknown', function (): void {
    $witness = new SyntheticP11ContingentFilesWitnesses;
    $service = new QualifyContingentExportFileAuthority($witness);

    $published = $service->publish([
        'export_id' => '01950000-0000-7000-8000-000000002201',
        'school_id' => '01950000-0000-7000-8000-000000002202',
        'ministry_id' => '01950000-0000-7000-8000-000000002203',
        'operation_id' => '01950000-0000-7000-8000-000000002204',
        'file_id' => '01950000-0000-7000-8000-000000002205',
        'ministry_jurisdiction_verified' => true,
        'permission' => 'gov.schools.dashboard.view',
        'source_universe_complete' => true,
        'sha256' => str_repeat('e', 64),
        'frozen_basis_hash' => str_repeat('f', 64),
        'lease_token' => 'lease-worker-1',
        'simulated_phase' => 'bytes',
        'simulated_outcome' => 'unknown',
    ]);

    expect(fn () => $service->recover([
        'export_id' => $published->exportId,
        'authority_rechecked' => true,
        'lease_token' => 'lease-stale-worker',
        'stale_worker' => true,
    ]))->toThrow(DomainException::class, 'Lease/phase fence rejected stale worker');

    $outage = $service->recover([
        'export_id' => $published->exportId,
        'authority_rechecked' => true,
        'lease_token' => 'lease-worker-1',
        'simulate_outage' => true,
    ]);
    expect($outage->outcome)->toBe('unknown')
        ->and($outage->mayDownload)->toBeFalse();

    $expired404 = $service->recover([
        'export_id' => $published->exportId,
        'authority_rechecked' => true,
        'lease_token' => 'lease-worker-2',
        'takeover_authorized' => true,
        'simulate_expired_bytes_404' => true,
    ]);
    expect($expired404->phase)->toBe('bytes')
        ->and($expired404->outcome)->toBe('rejected')
        ->and($expired404->mayBind)->toBeFalse();
});
