<?php

declare(strict_types=1);

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Infrastructure\Unavailable\Domain\UnavailableExactVersionBinding;
use Files\Tests\Support\SyntheticP11FilesWitnesses;
use InvalidArgumentException;

it('fails closed by default when exact-version binding protocol is unavailable', function (): void {
    $service = new BindExactVersionFile(new UnavailableExactVersionBinding);

    expect(fn () => $service->execute([
        'operation_id' => '01950000-0000-7000-8000-000000000001',
        'caller_service' => 'school',
        'owner_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'object_id' => '01950000-0000-7000-8000-000000000002',
        'expected_object_revision' => 1,
        'file_id' => '01950000-0000-7000-8000-000000000003',
        'file_version_id' => '01950000-0000-7000-8000-000000000003',
        'version_number' => 1,
        'sha256' => str_repeat('a', 64),
        'size_bytes' => 4096,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7 report',
        'binding_mechanism' => 'k2_atomic',
        'export_confirmed' => true,
        'confirmable' => true,
        'document_hash' => str_repeat('b', 64),
        'source_hash' => str_repeat('c', 64),
        'audience_hash' => str_repeat('d', 64),
        'renderer_version' => 'pdf-v1',
    ]))->toThrow(CapabilityUnavailable::class, 'exact_version_receipt_protocol_not_configured');
});

it('binds approved school report version to Files with immutable receipt and rejects diagnostic or spoofed inputs', function (): void {
    $witness = new SyntheticP11FilesWitnesses;
    $service = new BindExactVersionFile($witness);

    $command = [
        'operation_id' => '01950000-0000-7000-8000-000000000010',
        'caller_service' => 'school',
        'owner_service' => 'school',
        'object_type' => 'school_class_term_attendance_version',
        'object_id' => '01950000-0000-7000-8000-000000000011',
        'expected_object_revision' => 2,
        'file_id' => '01950000-0000-7000-8000-000000000012',
        'file_version_id' => '01950000-0000-7000-8000-000000000012',
        'version_number' => 1,
        'sha256' => str_repeat('1', 64),
        'size_bytes' => 8192,
        'content_type' => 'application/pdf',
        'sample_bytes' => '%PDF-1.7 school attendance report',
        'binding_mechanism' => 'k2_atomic',
        'export_confirmed' => true,
        'confirmable' => true,
        'document_hash' => str_repeat('2', 64),
        'source_hash' => str_repeat('3', 64),
        'audience_hash' => str_repeat('4', 64),
        'renderer_version' => 'pdf-v1',
    ];

    $receipt = $service->execute($command);
    expect($receipt->isCommitted())->toBeTrue()
        ->and($receipt->witnessKind)->toBe(SyntheticP11FilesWitnesses::WITNESS_KIND)
        ->and($receipt->versionNumber)->toBe(1)
        ->and($receipt->sha256)->toBe(str_repeat('1', 64));

    expect(fn () => $service->execute($command + ['scan_status' => 'clean']))
        ->toThrow(InvalidArgumentException::class, 'Retired Q05 scan_status');

    expect(fn () => $service->execute(array_replace($command, [
        'operation_id' => '01950000-0000-7000-8000-000000000019',
        'confirmable' => false,
    ])))->toThrow(DomainException::class, 'Diagnostic or unconfirmed school report preview');

    expect(fn () => $service->execute(array_replace($command, [
        'operation_id' => '01950000-0000-7000-8000-000000000020',
        'sample_bytes' => '<html><script>alert(1)</script></html>',
    ])))->toThrow(DomainException::class, 'Spoofed or executable payload rejected');
});
