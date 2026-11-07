<?php

declare(strict_types=1);

use ContentStudio\Application\KnowKit\ExtractAndReviewBookFragments;
use ContentStudio\Contracts\KnowKit\KnowKitBookExtractionPort;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;
use DomainException;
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

it('runs one authorized book through KnowKit extraction and subject review into a sealed corpus release', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    app()->instance(KnowKitBookExtractionPort::class, $witness);

    $service = app(ExtractAndReviewBookFragments::class);

    $cmd = [
        'source_id' => '01950000-0000-7000-8000-000000003301',
        'source_revision' => 1,
        'rights_revision' => 1,
        'source_legal_status' => 'approved',
        'rights_status' => 'active',
        'allowed_actions' => ['ocr.extraction', 'transformation.publication'],
        'parser_profile' => 'knowkit-local-text:v1',
        'parser_version' => '0.1.0',
        'ocr_version' => 'ocr-v1',
        'schema_version' => 'ir-v1',
        'file_version_id' => '01950000-0000-7000-8000-000000003302',
        'original_sha256' => str_repeat('b', 64),
    ];

    expect(fn () => DB::transaction(fn () => $service->extractAndReview($cmd)))
        ->toThrow(DomainException::class, 'must not run inside an active SQL transaction');

    $fragments = $service->extractAndReview($cmd);
    $release = $service->releaseReviewedCorpus([
        'release_id' => '0195REL0-0000-7000-8000-000000003303',
        'source_id' => $cmd['source_id'],
        'source_revision' => 1,
        'rights_revision' => 1,
        'original_id' => '01950000-0000-7000-8000-000000003304',
        'original_sha256' => $cmd['original_sha256'],
        'fragments' => $fragments,
    ]);

    expect($release->status)->toBe('published')
        ->and($release->fragmentIds)->toHaveCount(1)
        ->and($release->witnessKind)->toBe(SyntheticP11ContentKnowKitWitnesses::WITNESS_KIND);
});
