<?php

declare(strict_types=1);

use Library\Application\ResolveCorpusRelease;
use Library\Tests\Support\SyntheticP11LibraryCorpusWitness;

it('invalidates published Library corpus release and stops serving fragments after revocation', function (): void {
    $witness = new SyntheticP11LibraryCorpusWitness;
    $service = new ResolveCorpusRelease($witness);

    $snapshot = $service->publish([
        'release_id' => '0195LIB0-0000-7000-8000-000000004201',
        'source_id' => '01950000-0000-7000-8000-000000004202',
        'source_revision' => 1,
        'rights_revision' => 1,
        'original_version_id' => '01950000-0000-7000-8000-000000004203',
        'original_sha256' => str_repeat('c', 64),
        'subject_review_completed' => true,
        'fragments' => [
            ['section_index' => 0, 'text' => 'Первый закон Ньютона.', 'review_status' => 'approved'],
        ],
    ]);

    $invalidated = $service->invalidate([
        'release_id' => $snapshot->releaseId,
        'reason' => 'rights_revoked',
    ]);

    expect($invalidated->status)->toBe('invalidated_revoked')
        ->and($invalidated->invalidatedConsumers)->toBe(['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache']);

    $resolvedAfterRevoke = $service->resolveFragment([
        'release_id' => $snapshot->releaseId,
        'section_index' => 0,
        'educational_eligibility_verified' => true,
    ]);
    expect($resolvedAfterRevoke)->toBeNull();
});
