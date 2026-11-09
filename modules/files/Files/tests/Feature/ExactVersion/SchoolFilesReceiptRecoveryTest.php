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

it('distinguishes busy, absent, committed, and held receipts during school report recovery', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    app()->instance(ExactVersionBindingPort::class, $witness);

    $binder = app(BindExactVersionFile::class);
    $reconciler = app(ReconcileExactVersionReceipt::class);

    $busy = $reconciler->reconcile([
        'operation_id' => '01950000-0000-7000-8000-000000000301',
        'caller_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'actor_id' => '01950000-0000-7000-8000-000000000399',
        'current_authority_verified' => true,
        'simulate_busy_fence' => true,
    ]);
    expect($busy->status)->toBe('in_progress')
        ->and($busy->disclosureAllowed)->toBeFalse();

    $absent = $reconciler->reconcile([
        'operation_id' => '01950000-0000-7000-8000-000000000302',
        'caller_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'actor_id' => '01950000-0000-7000-8000-000000000399',
        'current_authority_verified' => true,
    ]);
    expect($absent->status)->toBe('absent');

    $bound = $binder->execute([
        'operation_id' => '01950000-0000-7000-8000-000000000303',
        'caller_service' => 'school',
        'owner_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'object_id' => '01950000-0000-7000-8000-000000000304',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000305',
        'file_version_id' => '01950000-0000-7000-8000-000000000305',
        'version_number' => 1,
        'sha256' => str_repeat('f', 64),
        'size_bytes' => 4096,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7',
        'binding_mechanism' => 'k2_atomic',
        'export_confirmed' => true,
        'confirmable' => true,
        'document_hash' => str_repeat('1', 64),
        'source_hash' => str_repeat('2', 64),
        'audience_hash' => str_repeat('3', 64),
        'renderer_version' => 'pdf-v1',
    ]);

    $witness->placeHold($bound->fileVersionId);
    $afterHold = $reconciler->reconcile([
        'operation_id' => $bound->operationId,
        'caller_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'actor_id' => '01950000-0000-7000-8000-000000000399',
        'expected_input_hash' => $bound->inputHash,
        'current_authority_verified' => true,
    ]);

    expect($afterHold->holdActive)->toBeTrue()
        ->and($afterHold->disclosureAllowed)->toBeFalse();

    expect(fn () => $reconciler->reconcile([
        'operation_id' => $bound->operationId,
        'caller_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'actor_id' => '01950000-0000-7000-8000-000000000399',
        'current_authority_verified' => false,
    ]))->toThrow(DomainException::class, 'Current actor and owner authority must be verified');
});
