<?php

declare(strict_types=1);

use AiCore\Application\Corpus\RetrieveAndInvalidateCorpus;
use AiCore\Contracts\Corpus\CorpusRetrievalInvalidationPort;
use AiCore\Tests\Support\SyntheticP11CorpusWitnesses;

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

it('detects stale revision selectors and withdrawn sources without retargeting to latest', function (): void {
    $witness = new SyntheticP11CorpusWitnesses;
    $witness->seedRelease(
        releaseId: '0195REL0-0000-7000-8000-000000005301',
        sourceId: '01950000-0000-7000-8000-000000005302',
        sourceRevision: 2,
        rightsRevision: 2,
        snapshotId: '01JSNAPSHOT000000000000030',
        sections: [
            0 => ['text' => 'Исправленное издание параграфа.', 'approved' => true, 'answer_key' => false],
        ],
    );
    app()->instance(CorpusRetrievalInvalidationPort::class, $witness);

    $service = app(RetrieveAndInvalidateCorpus::class);

    $staleRead = $service->retrieve([
        'school_id' => '01950000-0000-7000-8000-000000005310',
        'actor_id' => '01950000-0000-7000-8000-000000005311',
        'learner_id' => '01950000-0000-7000-8000-000000005311',
        'purpose' => 'lesson.read',
        'pre_top_k_eligibility_verified' => true,
        'source_id' => '01950000-0000-7000-8000-000000005302',
        'source_revision' => 1,
        'rights_revision' => 1,
        'release_id' => '0195REL0-0000-7000-8000-000000005301',
        'section_index' => 0,
    ]);
    expect($staleRead->outcome)->toBe('stale')
        ->and($staleRead->passageText)->toBeNull();

    $withdrawn = $service->invalidate([
        'release_id' => '0195REL0-0000-7000-8000-000000005301',
        'source_id' => '01950000-0000-7000-8000-000000005302',
        'source_revision' => 2,
        'rights_revision' => 2,
        'reason' => 'source_withdrawn',
        'historical_run_ids' => ['ai-run-99'],
    ]);
    expect($withdrawn->outcome)->toBe('withdrawn')
        ->and($withdrawn->passageText)->toBeNull();
});
