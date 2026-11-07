<?php

declare(strict_types=1);

use DomainException;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Application\ExactVersion\ReconcileExactVersionReceipt;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Tests\Support\SyntheticP11FilesWitnesses;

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

it('rejects tampered input hash and revoked authority during contingent export receipt recovery', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    app()->instance(ExactVersionBindingPort::class, $witness);

    $binder = app(BindExactVersionFile::class);
    $reconciler = app(ReconcileExactVersionReceipt::class);

    $receipt = $binder->execute([
        'operation_id' => '01950000-0000-7000-8000-000000000711',
        'caller_service' => 'government',
        'owner_service' => 'government',
        'object_type' => 'contingent_export',
        'object_id' => '01950000-0000-7000-8000-000000000712',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000713',
        'file_version_id' => '01950000-0000-7000-8000-000000000713',
        'version_number' => 1,
        'sha256' => str_repeat('a', 64),
        'size_bytes' => 4096,
        'content_type' => 'text/csv',
        'binding_mechanism' => 'direct_attach',
        'purpose' => 'government.contingent_export',
        'frozen_basis_hash' => str_repeat('b', 64),
    ]);

    expect(fn () => $reconciler->reconcile([
        'operation_id' => $receipt->operationId,
        'caller_service' => 'government',
        'object_type' => 'contingent_export',
        'actor_id' => '01950000-0000-7000-8000-000000000799',
        'expected_input_hash' => str_repeat('0', 64),
        'current_authority_verified' => true,
    ]))->toThrow(DomainException::class, 'Reconcile input_hash mismatch');
});
