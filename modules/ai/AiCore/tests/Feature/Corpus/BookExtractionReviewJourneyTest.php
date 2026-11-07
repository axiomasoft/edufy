<?php

declare(strict_types=1);

use AiCore\Application\Corpus\RetrieveAndInvalidateCorpus;
use AiCore\Contracts\Corpus\CorpusRetrievalInvalidationPort;
use AiCore\Tests\Support\SyntheticP11CorpusWitnesses;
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

it('enforces actor-to-learner binding, pre-top-k eligibility, and SQL transaction guard in AiCore corpus retrieval', function (): void {
    $witness = new SyntheticP11CorpusWitnesses;
    app()->instance(CorpusRetrievalInvalidationPort::class, $witness);

    $service = app(RetrieveAndInvalidateCorpus::class);

    $query = [
        'school_id' => '01950000-0000-7000-8000-000000005101',
        'actor_id' => '01950000-0000-7000-8000-000000005102',
        'learner_id' => '01950000-0000-7000-8000-000000005102',
        'purpose' => 'lesson.read',
        'pre_top_k_eligibility_verified' => true,
        'source_id' => '01950000-0000-7000-8000-000000005103',
        'source_revision' => 1,
        'rights_revision' => 1,
        'release_id' => '0195REL0-0000-7000-8000-000000005104',
        'section_index' => 0,
    ];

    expect(fn () => DB::transaction(fn () => $service->retrieve($query)))
        ->toThrow(DomainException::class, 'must not run inside an active SQL transaction');

    expect(fn () => $service->retrieve(array_replace($query, [
        'actor_id' => '01950000-0000-7000-8000-000000005199',
    ])))->toThrow(DomainException::class, 'binds actor credential strictly to the current learner');

    expect(fn () => $service->retrieve(array_replace($query, [
        'pre_top_k_eligibility_verified' => false,
    ])))->toThrow(DomainException::class, 'Educational eligibility (school scope, age, active enrollment/consent) must constrain retrieval before top-k');
});
