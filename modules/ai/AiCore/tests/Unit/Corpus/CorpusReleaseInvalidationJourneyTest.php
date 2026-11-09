<?php

declare(strict_types=1);

use AiCore\Application\Corpus\RetrieveAndInvalidateCorpus;
use AiCore\Tests\Support\SyntheticP11CorpusWitnesses;

it('invalidates AiCore derivative, profile, summary, index, and cache lineage on revoke and annotates historical runs', function (): void {
    $witness = new SyntheticP11CorpusWitnesses;
    $witness->seedRelease(
        releaseId: '0195REL0-0000-7000-8000-000000005201',
        sourceId: '01950000-0000-7000-8000-000000005202',
        sourceRevision: 1,
        rightsRevision: 1,
        snapshotId: '01JSNAPSHOT000000000000020',
        sections: [
            0 => ['text' => 'Закон сохранения импульса.', 'approved' => true, 'answer_key' => false],
        ],
    );

    $service = new RetrieveAndInvalidateCorpus($witness);

    $invalidated = $service->invalidate([
        'release_id' => '0195REL0-0000-7000-8000-000000005201',
        'source_id' => '01950000-0000-7000-8000-000000005202',
        'source_revision' => 1,
        'rights_revision' => 1,
        'reason' => 'rights_revoked',
        'historical_run_ids' => ['ai-run-1', 'ai-run-2'],
    ]);

    expect($invalidated->outcome)->toBe('denied')
        ->and($invalidated->passageText)->toBeNull()
        ->and($invalidated->invalidatedCaches)->toBe(['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache'])
        ->and($invalidated->annotatedRunIds)->toBe(['ai-run-1', 'ai-run-2']);

    $subsequentRead = $service->retrieve([
        'school_id' => '01950000-0000-7000-8000-000000005210',
        'actor_id' => '01950000-0000-7000-8000-000000005211',
        'learner_id' => '01950000-0000-7000-8000-000000005211',
        'purpose' => 'lesson.read',
        'pre_top_k_eligibility_verified' => true,
        'source_id' => '01950000-0000-7000-8000-000000005202',
        'source_revision' => 1,
        'rights_revision' => 1,
        'release_id' => '0195REL0-0000-7000-8000-000000005201',
        'section_index' => 0,
    ]);

    expect($subsequentRead->outcome)->toBe('denied')
        ->and($subsequentRead->passageText)->toBeNull()
        ->and($subsequentRead->annotatedRunIds)->toBe(['ai-run-1', 'ai-run-2']);
});
