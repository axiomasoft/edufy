<?php

declare(strict_types=1);

use AiCore\Application\Corpus\RetrieveAndInvalidateCorpus;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableCorpusRetrievalInvalidation;
use AiCore\Tests\Support\SyntheticP11CorpusWitnesses;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed when AiCore corpus retrieval capability is unavailable', function (): void {
    $service = new RetrieveAndInvalidateCorpus(new UnavailableCorpusRetrievalInvalidation);

    expect(fn () => $service->retrieve([
        'school_id' => '01950000-0000-7000-8000-000000005001',
        'actor_id' => '01950000-0000-7000-8000-000000005002',
        'learner_id' => '01950000-0000-7000-8000-000000005002',
        'purpose' => 'lesson.read',
        'pre_top_k_eligibility_verified' => true,
        'source_id' => '01950000-0000-7000-8000-000000005003',
        'source_revision' => 1,
        'rights_revision' => 1,
        'release_id' => '0195REL0-0000-7000-8000-000000005004',
        'section_index' => 0,
    ]))->toThrow(CapabilityUnavailable::class, 'qualified_knowledge_retrieval_capability_unavailable');
});

it('retrieves grounded reviewed passage with sha-256 verification and withholds answer-key or uncertain disclosure', function (): void {
    $witness = new SyntheticP11CorpusWitnesses;
    $witness->seedRelease(
        releaseId: '0195REL0-0000-7000-8000-000000005010',
        sourceId: '01950000-0000-7000-8000-000000005011',
        sourceRevision: 1,
        rightsRevision: 1,
        snapshotId: '01JSNAPSHOT000000000000010',
        sections: [
            0 => ['text' => 'Квадратным уравнением называется уравнение вида ax^2 + bx + c = 0.', 'approved' => true, 'answer_key' => false],
            1 => ['text' => 'Ответы к контрольной работе: 1) 42.', 'approved' => true, 'answer_key' => true],
        ],
    );

    $service = new RetrieveAndInvalidateCorpus($witness);

    $baseQuery = [
        'school_id' => '01950000-0000-7000-8000-000000005001',
        'actor_id' => '01950000-0000-7000-8000-000000005002',
        'learner_id' => '01950000-0000-7000-8000-000000005002',
        'purpose' => 'lesson.read',
        'pre_top_k_eligibility_verified' => true,
        'source_id' => '01950000-0000-7000-8000-000000005011',
        'source_revision' => 1,
        'rights_revision' => 1,
        'release_id' => '0195REL0-0000-7000-8000-000000005010',
        'section_index' => 0,
    ];

    $available = $service->retrieve($baseQuery);
    expect($available->outcome)->toBe('available')
        ->and($available->passageText)->toContain('Квадратным уравнением')
        ->and($available->passageSha256)->toStartWith('sha-256:')
        ->and($available->witnessKind)->toBe(SyntheticP11CorpusWitnesses::WITNESS_KIND);

    $answerKeySection = $service->retrieve(array_replace($baseQuery, ['section_index' => 1]));
    expect($answerKeySection->outcome)->toBe('unpublished')
        ->and($answerKeySection->passageText)->toBeNull();

    $uncertain = $service->retrieve(array_replace($baseQuery, ['simulate_uncertain_disclosure_commit' => true]));
    expect($uncertain->outcome)->toBe('unknown')
        ->and($uncertain->passageText)->toBeNull();
});
