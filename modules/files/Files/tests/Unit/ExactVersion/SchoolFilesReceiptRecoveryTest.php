<?php

declare(strict_types=1);

use DomainException;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Application\ExactVersion\ReconcileExactVersionReceipt;
use Files\Tests\Support\SyntheticP11FilesWitnesses;

it('replays identical school export operation after lost reply and rejects ministry vetting status substitution', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    $binder = new BindExactVersionFile($witness);
    $reconciler = new ReconcileExactVersionReceipt($witness);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000000210',
        'caller_service' => 'school',
        'owner_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'object_id' => '01950000-0000-7000-8000-000000000211',
        'expected_object_revision' => 3,
        'file_id' => '01950000-0000-7000-8000-000000000212',
        'file_version_id' => '01950000-0000-7000-8000-000000000212',
        'version_number' => 1,
        'sha256' => str_repeat('e', 64),
        'size_bytes' => 5120,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7',
        'binding_mechanism' => 'k2_atomic',
        'export_confirmed' => true,
        'confirmable' => true,
        'document_hash' => str_repeat('1', 64),
        'source_hash' => str_repeat('2', 64),
        'audience_hash' => str_repeat('3', 64),
        'renderer_version' => 'pdf-v1',
    ];

    $first = $binder->execute($command);
    $replay = $binder->execute($command);

    expect($replay->receiptId)->toBe($first->receiptId)
        ->and($replay->bindingId)->toBe($first->bindingId);

    $reconciled = $reconciler->reconcile([
        'operation_id' => $command['operation_id'],
        'caller_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'actor_id' => '01950000-0000-7000-8000-000000000299',
        'expected_input_hash' => $first->inputHash,
        'current_authority_verified' => true,
    ]);

    expect($reconciled->status)->toBe('committed')
        ->and($reconciled->disclosureAllowed)->toBeTrue();

    expect(fn () => $reconciler->reconcile([
        'operation_id' => $command['operation_id'],
        'caller_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'actor_id' => '01950000-0000-7000-8000-000000000299',
        'current_authority_verified' => true,
        'status_endpoint' => 'ministry_staff_verification',
    ]))->toThrow(DomainException::class, 'Ministry-staff prepared-status endpoint cannot substitute');
});
