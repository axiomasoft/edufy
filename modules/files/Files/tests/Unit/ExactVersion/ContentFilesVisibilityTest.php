<?php

declare(strict_types=1);

use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Application\ExactVersion\ReconcileExactVersionReceipt;
use Files\Tests\Support\SyntheticP11FilesWitnesses;

it('prevents bounded section visibility or public visibility from overriding owner denial on full original download', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    $binder = new BindExactVersionFile($witness);
    $reconciler = new ReconcileExactVersionReceipt($witness);

    $receipt = $binder->execute([
        'operation_id' => '01950000-0000-7000-8000-000000000501',
        'caller_service' => 'content',
        'owner_service' => 'content',
        'object_type' => 'kb_material_original',
        'object_id' => '01950000-0000-7000-8000-000000000502',
        'expected_object_revision' => 2,
        'file_id' => '01950000-0000-7000-8000-000000000503',
        'file_version_id' => '01950000-0000-7000-8000-000000000503',
        'version_number' => 1,
        'sha256' => str_repeat('5', 64),
        'size_bytes' => 10240,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7',
        'binding_mechanism' => 'content_appointed_callback',
        'rights_revision' => 2,
        'processing_policy_ref' => 'policy://content/m1-v1',
    ]);

    $boundedAttempt = $reconciler->checkVisibility([
        'file_version_id' => $receipt->fileVersionId,
        'action' => 'original_download',
        'bounded_section_only' => true,
    ]);
    expect($boundedAttempt['allowed'])->toBeFalse()
        ->and($boundedAttempt['reason'])->toBe('bounded_section_grant_cannot_disclose_full_original');

    $publicShortcut = $reconciler->checkVisibility([
        'file_version_id' => $receipt->fileVersionId,
        'public_visibility_shortcut' => true,
        'owner_allows' => false,
    ]);
    expect($publicShortcut['allowed'])->toBeFalse()
        ->and($publicShortcut['reason'])->toBe('public_visibility_cannot_override_owner_denial');
});
