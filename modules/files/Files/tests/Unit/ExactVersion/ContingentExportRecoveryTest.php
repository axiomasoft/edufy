<?php

declare(strict_types=1);

use DomainException;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Application\ExactVersion\ReconcileExactVersionReceipt;
use Files\Tests\Support\SyntheticP11FilesWitnesses;

it('recovers contingent export receipt idempotently and refuses altered basis replay', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    $binder = new BindExactVersionFile($witness);
    $reconciler = new ReconcileExactVersionReceipt($witness);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000000701',
        'caller_service' => 'government',
        'owner_service' => 'government',
        'object_type' => 'contingent_export',
        'object_id' => '01950000-0000-7000-8000-000000000702',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000703',
        'file_version_id' => '01950000-0000-7000-8000-000000000703',
        'version_number' => 1,
        'sha256' => str_repeat('a', 64),
        'size_bytes' => 4096,
        'content_type' => 'text/csv',
        'binding_mechanism' => 'direct_attach',
        'purpose' => 'government.contingent_export',
        'frozen_basis_hash' => str_repeat('b', 64),
    ];

    $first = $binder->execute($command);
    $recovered = $reconciler->reconcile([
        'operation_id' => $command['operation_id'],
        'caller_service' => 'government',
        'object_type' => 'contingent_export',
        'actor_id' => '01950000-0000-7000-8000-000000000799',
        'expected_input_hash' => $first->inputHash,
        'current_authority_verified' => true,
    ]);

    expect($recovered->receiptId)->toBe($first->receiptId);

    expect(fn () => $binder->execute(array_replace($command, [
        'size_bytes' => 8192,
    ])))->toThrow(DomainException::class, 'Idempotent replay conflict');
});
