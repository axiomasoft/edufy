<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Domain\Models\UploadIntent;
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

it('binds contingent export upload intent to exact version receipt on PG16', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    app()->instance(ExactVersionBindingPort::class, $witness);

    $intent = UploadIntent::query()->updateOrCreate(
        ['id' => '01950000-0000-7000-8000-000000000611'],
        [
            'caller_service' => 'government',
            'purpose' => 'government.contingent_export',
            'content_type' => 'text/csv',
            'size_bytes' => 2048,
            'sha256' => str_repeat('c', 64),
            'scope_type' => 'school',
            'scope_id' => '01950000-0000-7000-8000-000000000699',
            'expires_at' => CarbonImmutable::now()->addMinutes(15),
        ]
    );

    $receipt = app(BindExactVersionFile::class)->execute([
        'operation_id' => '01950000-0000-7000-8000-000000000612',
        'caller_service' => 'government',
        'owner_service' => 'government',
        'object_type' => 'contingent_export',
        'object_id' => '01950000-0000-7000-8000-000000000613',
        'expected_object_revision' => 1,
        'file_id' => $intent->id,
        'file_version_id' => $intent->id,
        'version_number' => 1,
        'sha256' => $intent->sha256,
        'size_bytes' => (int) $intent->size_bytes,
        'content_type' => $intent->content_type,
        'binding_mechanism' => 'direct_attach',
        'purpose' => $intent->purpose,
        'frozen_basis_hash' => str_repeat('d', 64),
    ]);

    expect($receipt->fileId)->toBe($intent->id)
        ->and($receipt->sha256)->toBe($intent->sha256)
        ->and($receipt->isCommitted())->toBeTrue();
});
