<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Domain\Models\UploadIntent;
use Files\Tests\Support\SyntheticP11FilesWitnesses;
use Illuminate\Support\Facades\DB;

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

it('enforces fail-closed default and transaction guard for school report exact-version export on PG16', function (): void {
    $service = app(BindExactVersionFile::class);

    $payload = [
        'operation_id' => '01950000-0000-7000-8000-000000000101',
        'caller_service' => 'school',
        'owner_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'object_id' => '01950000-0000-7000-8000-000000000102',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000103',
        'file_version_id' => '01950000-0000-7000-8000-000000000103',
        'version_number' => 1,
        'sha256' => str_repeat('a', 64),
        'size_bytes' => 4096,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7',
        'binding_mechanism' => 'k2_atomic',
        'export_confirmed' => true,
        'confirmable' => true,
        'document_hash' => str_repeat('b', 64),
        'source_hash' => str_repeat('c', 64),
        'audience_hash' => str_repeat('d', 64),
        'renderer_version' => 'pdf-v1',
    ];

    expect(fn () => DB::transaction(fn () => $service->execute($payload)))
        ->toThrow(DomainException::class, 'must not run inside an active SQL transaction');

    expect(fn () => $service->execute($payload))
        ->toThrow(CapabilityUnavailable::class, 'exact_version_receipt_protocol_not_configured');

    $intent = UploadIntent::query()->updateOrCreate(
        ['id' => '01950000-0000-7000-8000-000000000103'],
        [
            'caller_service' => 'school',
            'purpose' => 'school.report_export',
            'content_type' => 'application/pdf',
            'size_bytes' => 4096,
            'sha256' => str_repeat('a', 64),
            'scope_type' => 'school',
            'scope_id' => '01950000-0000-7000-8000-000000000199',
            'expires_at' => CarbonImmutable::now()->addMinutes(15),
        ]
    );

    $witness = new SyntheticP11FilesWitnesses;
    app()->instance(ExactVersionBindingPort::class, $witness);
    app()->forgetInstance(BindExactVersionFile::class);

    $receipt = app(BindExactVersionFile::class)->execute($payload + ['file_id' => $intent->id, 'file_version_id' => $intent->id]);
    expect($receipt->fileVersionId)->toBe($intent->id)
        ->and($receipt->isCommitted())->toBeTrue()
        ->and($receipt->witnessKind)->toBe(SyntheticP11FilesWitnesses::WITNESS_KIND);
});
