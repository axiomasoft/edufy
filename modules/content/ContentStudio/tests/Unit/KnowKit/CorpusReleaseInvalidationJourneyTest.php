<?php

declare(strict_types=1);

use ContentStudio\Application\KnowKit\ExtractAndReviewBookFragments;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;

it('invalidates derivatives, corpus, profile bindings, summaries, indexes, and caches on source revoke or correction', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    $service = new ExtractAndReviewBookFragments($witness);

    $fragments = $service->extractAndReview([
        'source_id' => '01950000-0000-7000-8000-000000003401',
        'source_legal_status' => 'approved',
        'rights_status' => 'active',
        'allowed_actions' => ['ocr.extraction'],
        'parser_profile' => 'knowkit-local-text:v1',
        'parser_version' => '0.1.0',
        'ocr_version' => 'ocr-v1',
        'schema_version' => 'ir-v1',
        'file_version_id' => '01950000-0000-7000-8000-000000003402',
        'original_sha256' => str_repeat('c', 64),
    ]);

    $release = $service->releaseReviewedCorpus([
        'release_id' => '0195REL0-0000-7000-8000-000000003403',
        'source_id' => '01950000-0000-7000-8000-000000003401',
        'original_id' => '01950000-0000-7000-8000-000000003404',
        'original_sha256' => str_repeat('c', 64),
        'fragments' => $fragments,
    ]);

    $invalidated = $service->invalidateOnRevokeOrCorrection([
        'release_id' => $release->releaseId,
        'reason' => 'rights_revoked',
        'historical_run_ids' => ['run-hist-1', 'run-hist-2'],
    ]);

    expect($invalidated->status)->toBe('invalidated_revoked')
        ->and($invalidated->fragmentIds)->toBeEmpty()
        ->and($invalidated->invalidatedTargets)->toBe(['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache'])
        ->and($invalidated->annotatedHistoricalRunIds)->toBe(['run-hist-1', 'run-hist-2']);
});
