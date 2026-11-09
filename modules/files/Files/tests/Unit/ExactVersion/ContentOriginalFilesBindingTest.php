<?php

declare(strict_types=1);

use DomainException;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Tests\Support\SyntheticP11FilesWitnesses;

it('binds Content originals via content_appointed_callback and forbids content_runtime K2 EXECUTE', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    $service = new BindExactVersionFile($witness);

    $base = [
        'operation_id' => '01950000-0000-7000-8000-000000000401',
        'caller_service' => 'content',
        'owner_service' => 'content',
        'object_type' => 'kb_material_original',
        'object_id' => '01950000-0000-7000-8000-000000000402',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000403',
        'file_version_id' => '01950000-0000-7000-8000-000000000403',
        'version_number' => 1,
        'sha256' => str_repeat('9', 64),
        'size_bytes' => 16384,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7 textbook original',
        'binding_mechanism' => 'content_appointed_callback',
        'db_role' => 'content_runtime',
        'rights_revision' => 1,
        'processing_policy_ref' => 'policy://content/m1-v1',
    ];

    $receipt = $service->execute($base);
    expect($receipt->isCommitted())->toBeTrue()
        ->and($receipt->bindingMechanism)->toBe('content_appointed_callback')
        ->and($receipt->witnessKind)->toBe(SyntheticP11FilesWitnesses::WITNESS_KIND);

    expect(fn () => $service->execute(array_replace($base, [
        'operation_id' => '01950000-0000-7000-8000-000000000409',
        'binding_mechanism' => 'k2_atomic',
    ])))->toThrow(DomainException::class, 'content_runtime has no K2 EXECUTE grant');
});
