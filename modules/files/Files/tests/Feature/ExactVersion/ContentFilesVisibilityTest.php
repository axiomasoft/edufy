<?php

declare(strict_types=1);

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

it('enforces exact file version number, owner object revision, and revocation on Files visibility checks', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    app()->instance(ExactVersionBindingPort::class, $witness);

    $binder = app(BindExactVersionFile::class);
    $reconciler = app(ReconcileExactVersionReceipt::class);

    $receipt = $binder->execute([
        'operation_id' => '01950000-0000-7000-8000-000000000511',
        'caller_service' => 'content',
        'owner_service' => 'content',
        'object_type' => 'kb_material_original',
        'object_id' => '01950000-0000-7000-8000-000000000512',
        'expected_object_revision' => 4,
        'file_id' => '01950000-0000-7000-8000-000000000513',
        'file_version_id' => '01950000-0000-7000-8000-000000000513',
        'version_number' => 2,
        'sha256' => str_repeat('6', 64),
        'size_bytes' => 10240,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7',
        'binding_mechanism' => 'content_appointed_callback',
        'rights_revision' => 1,
        'processing_policy_ref' => 'policy://content/m1-v1',
    ]);

    $staleVersion = $reconciler->checkVisibility([
        'file_version_id' => $receipt->fileVersionId,
        'expected_version_number' => 1,
        'expected_object_revision' => 4,
    ]);
    expect($staleVersion['allowed'])->toBeFalse()
        ->and($staleVersion['reason'])->toBe('stale_file_version_number');

    $staleObject = $reconciler->checkVisibility([
        'file_version_id' => $receipt->fileVersionId,
        'expected_version_number' => 2,
        'expected_object_revision' => 3,
    ]);
    expect($staleObject['allowed'])->toBeFalse()
        ->and($staleObject['reason'])->toBe('stale_owner_object_revision');

    $valid = $reconciler->checkVisibility([
        'file_version_id' => $receipt->fileVersionId,
        'expected_version_number' => 2,
        'expected_object_revision' => 4,
    ]);
    expect($valid['allowed'])->toBeTrue();

    $witness->revokeVersion($receipt->fileVersionId);
    $afterRevoke = $reconciler->checkVisibility([
        'file_version_id' => $receipt->fileVersionId,
        'expected_version_number' => 2,
        'expected_object_revision' => 4,
    ]);
    expect($afterRevoke['allowed'])->toBeFalse()
        ->and($afterRevoke['reason'])->toBe('binding_or_rights_revoked');
});
