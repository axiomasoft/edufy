<?php

declare(strict_types=1);

use DomainException;
use Files\Application\ExactVersion\BindExactVersionFile;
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

it('rejects silent byte replacement on the same file_version_id and expired unaccepted upload intents', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    app()->instance(ExactVersionBindingPort::class, $witness);

    $service = app(BindExactVersionFile::class);

    $base = [
        'operation_id' => '01950000-0000-7000-8000-000000000411',
        'caller_service' => 'content',
        'owner_service' => 'content',
        'object_type' => 'kb_material_original',
        'object_id' => '01950000-0000-7000-8000-000000000412',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000413',
        'file_version_id' => '01950000-0000-7000-8000-000000000413',
        'version_number' => 1,
        'sha256' => str_repeat('7', 64),
        'size_bytes' => 12288,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7',
        'binding_mechanism' => 'content_appointed_callback',
        'rights_revision' => 1,
        'processing_policy_ref' => 'policy://content/m1-v1',
    ];

    $service->execute($base);

    expect(fn () => $service->execute(array_replace($base, [
        'operation_id' => '01950000-0000-7000-8000-000000000414',
        'sha256' => str_repeat('8', 64),
    ])))->toThrow(DomainException::class, 'Immutable file version violation');

    expect(fn () => $service->execute(array_replace($base, [
        'operation_id' => '01950000-0000-7000-8000-000000000415',
        'file_id' => '01950000-0000-7000-8000-000000000416',
        'file_version_id' => '01950000-0000-7000-8000-000000000416',
        'intent_expired' => true,
        'bytes_accepted' => false,
    ])))->toThrow(DomainException::class, 'Expired unaccepted upload intent');
});
