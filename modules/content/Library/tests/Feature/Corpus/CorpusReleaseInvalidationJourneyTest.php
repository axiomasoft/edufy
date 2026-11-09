<?php

declare(strict_types=1);

use Library\Application\ResolveCorpusRelease;
use Library\Contracts\CorpusReleasePort;
use Library\Tests\Support\SyntheticP11LibraryCorpusWitness;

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

it('refuses stale source_revision reads and marks corrected corpus releases as invalidated_corrected', function (): void {
    $witness = new SyntheticP11LibraryCorpusWitness;
    app()->instance(CorpusReleasePort::class, $witness);

    $service = app(ResolveCorpusRelease::class);

    $snapshot = $service->publish([
        'release_id' => '0195LIB0-0000-7000-8000-000000004301',
        'source_id' => '01950000-0000-7000-8000-000000004302',
        'source_revision' => 2,
        'rights_revision' => 1,
        'original_version_id' => '01950000-0000-7000-8000-000000004303',
        'original_sha256' => str_repeat('d', 64),
        'subject_review_completed' => true,
        'fragments' => [
            ['section_index' => 0, 'text' => 'Второй закон Ньютона: F = ma.', 'review_status' => 'approved'],
        ],
    ]);

    $staleLookup = $service->resolveFragment([
        'release_id' => $snapshot->releaseId,
        'section_index' => 0,
        'expected_source_revision' => 1,
        'educational_eligibility_verified' => true,
    ]);
    expect($staleLookup)->toBeNull();

    $corrected = $service->invalidate([
        'release_id' => $snapshot->releaseId,
        'reason' => 'source_corrected',
    ]);
    expect($corrected->status)->toBe('invalidated_corrected');
});
