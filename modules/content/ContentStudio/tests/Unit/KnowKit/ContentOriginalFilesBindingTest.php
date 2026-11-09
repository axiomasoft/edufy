<?php

declare(strict_types=1);

use ContentStudio\Application\FilesBinding\BindContentOriginalToFiles;
use ContentStudio\Infrastructure\Unavailable\Domain\UnavailableContentOriginalFilesBinding;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed when Content original Files binding authority is unavailable', function (): void {
    $service = new BindContentOriginalToFiles(new UnavailableContentOriginalFilesBinding);

    expect(fn () => $service->bind([
        'operation_id' => '01950000-0000-7000-8000-000000003001',
        'source_id' => '01950000-0000-7000-8000-000000003002',
        'source_revision' => 1,
        'original_id' => '01950000-0000-7000-8000-000000003003',
        'rights_revision' => 1,
        'file_version_id' => '01950000-0000-7000-8000-000000003004',
        'version_number' => 1,
        'sha256' => str_repeat('a', 64),
        'size_bytes' => 16384,
        'content_type' => 'application/pdf',
        'reviewer_authenticated' => true,
        'processing_policy_ref' => 'policy://content/m1',
        'processing_policy_revision' => 'v1',
    ]))->toThrow(CapabilityUnavailable::class, 'content_files_binding_authority_unavailable');
});

it('binds ContentStudio original under explicit content_runtime authority and preserves H10 unknown Commerce capture custody', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    $service = new BindContentOriginalToFiles($witness);

    $base = [
        'operation_id' => '01950000-0000-7000-8000-000000003010',
        'source_id' => '01950000-0000-7000-8000-000000003011',
        'source_revision' => 1,
        'expected_source_revision' => 1,
        'original_id' => '01950000-0000-7000-8000-000000003012',
        'rights_revision' => 1,
        'file_version_id' => '01950000-0000-7000-8000-000000003013',
        'version_number' => 1,
        'sha256' => str_repeat('b', 64),
        'size_bytes' => 32768,
        'content_type' => 'application/pdf',
        'reviewer_authenticated' => true,
        'processing_policy_ref' => 'policy://content/m1',
        'processing_policy_revision' => 'v1',
        'commerce_capture_status' => 'unknown',
    ];

    $receipt = $service->bind($base);
    expect($receipt->bindingAuthority)->toBe('content_runtime')
        ->and($receipt->status)->toBe('committed')
        ->and($receipt->commerceCaptureStatus)->toBe('unknown')
        ->and($receipt->witnessKind)->toBe(SyntheticP11ContentKnowKitWitnesses::WITNESS_KIND);

    expect(fn () => $service->bind(array_replace($base, [
        'operation_id' => '01950000-0000-7000-8000-000000003019',
        'use_k2_execute' => true,
    ])))->toThrow(DomainException::class, 'content_runtime has no K2 EXECUTE grant');

    expect(fn () => $service->bind(array_replace($base, [
        'operation_id' => '01950000-0000-7000-8000-000000003020',
        'auto_release_or_publish_paid' => true,
    ])))->toThrow(DomainException::class, 'Unknown Commerce capture must preserve reservation custody');
});
