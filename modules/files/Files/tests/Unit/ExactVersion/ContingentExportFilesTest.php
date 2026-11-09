<?php

declare(strict_types=1);

use DomainException;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Tests\Support\SyntheticP11FilesWitnesses;

it('qualifies Government contingent export direct_attach separately from school report k2_atomic binding', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    $service = new BindExactVersionFile($witness);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000000601',
        'caller_service' => 'government',
        'owner_service' => 'government',
        'object_type' => 'contingent_export',
        'object_id' => '01950000-0000-7000-8000-000000000602',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000603',
        'file_version_id' => '01950000-0000-7000-8000-000000000603',
        'version_number' => 1,
        'sha256' => str_repeat('c', 64),
        'size_bytes' => 2048,
        'content_type' => 'text/csv',
        'binding_mechanism' => 'direct_attach',
        'purpose' => 'government.contingent_export',
        'frozen_basis_hash' => str_repeat('d', 64),
    ];

    $receipt = $service->execute($command);
    expect($receipt->isCommitted())->toBeTrue()
        ->and($receipt->bindingMechanism)->toBe('direct_attach')
        ->and($receipt->witnessKind)->toBe(SyntheticP11FilesWitnesses::WITNESS_KIND);

    expect(fn () => $service->execute(array_replace($command, [
        'operation_id' => '01950000-0000-7000-8000-000000000609',
        'caller_service' => 'school',
    ])))->toThrow(DomainException::class, 'Contingent export binding requires government caller/owner');
});
