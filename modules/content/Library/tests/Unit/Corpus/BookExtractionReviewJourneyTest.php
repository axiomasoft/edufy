<?php

declare(strict_types=1);

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Library\Application\ResolveCorpusRelease;
use Library\Contracts\CorpusReleasePort;
use Library\Infrastructure\Unavailable\Domain\UnavailableCorpusRelease;
use Library\Tests\Support\SyntheticP11LibraryCorpusWitness;

it('fails closed when Library corpus release capability is unavailable', function (): void {
    $service = new ResolveCorpusRelease(new UnavailableCorpusRelease);

    expect(fn () => $service->publish([
        'source_id' => '01950000-0000-7000-8000-000000004001',
        'original_version_id' => '01950000-0000-7000-8000-000000004002',
        'original_sha256' => str_repeat('a', 64),
        'subject_review_completed' => true,
        'fragments' => [
            ['section_index' => 0, 'text' => 'Fragment 1', 'review_status' => 'approved'],
        ],
    ]))->toThrow(CapabilityUnavailable::class, 'qualified_knowledge_retrieval_capability_unavailable');
});

it('seals reviewed fragments into a Library corpus release and enforces pre-top-k educational eligibility', function (): void {
    $witness = new SyntheticP11LibraryCorpusWitness;
    $service = new ResolveCorpusRelease($witness);

    $snapshot = $service->publish([
        'release_id' => '0195LIB0-0000-7000-8000-000000004010',
        'source_id' => '01950000-0000-7000-8000-000000004011',
        'source_revision' => 1,
        'rights_revision' => 1,
        'original_version_id' => '01950000-0000-7000-8000-000000004012',
        'original_sha256' => str_repeat('a', 64),
        'subject_review_completed' => true,
        'fragments' => [
            ['section_index' => 0, 'text' => 'Закон Ома для участка цепи: I = U / R.', 'review_status' => 'approved'],
        ],
    ]);

    expect($snapshot->status)->toBe('sealed_published')
        ->and($snapshot->witnessKind)->toBe(SyntheticP11LibraryCorpusWitness::WITNESS_KIND);

    expect(fn () => $service->resolveFragment([
        'release_id' => $snapshot->releaseId,
        'section_index' => 0,
        'educational_eligibility_verified' => false,
    ]))->toThrow(DomainException::class, 'Educational eligibility (scope, age, current rights) must constrain retrieval before top-k');

    $fragment = $service->resolveFragment([
        'release_id' => $snapshot->releaseId,
        'section_index' => 0,
        'educational_eligibility_verified' => true,
    ]);
    expect($fragment)->not->toBeNull()
        ->and($fragment['text'])->toContain('Закон Ома');
});

it('rejects unsafe and malformed review flags before publishing the corpus', function (string $flag, mixed $value): void {
    $port = Mockery::mock(CorpusReleasePort::class);
    $port->shouldNotReceive('publishReviewedCorpus');

    expect(fn () => (new ResolveCorpusRelease($port))->publish([
        'subject_review_completed' => true,
        'fragments' => [['review_status' => 'approved', $flag => $value]],
    ]))->toThrow(DomainException::class);
})->with(['answer_key', 'formula_loss', 'prompt_injection'])->with([true, 1, 0, 'true', 'false', '1', '0', null]);

it('publishes approved fragments with absent or explicit false review flags unchanged', function (): void {
    $command = ['subject_review_completed' => true, 'fragments' => [
        ['review_status' => 'approved', 'text' => 'safe'],
        ['review_status' => 'approved', 'text' => 'safe too', 'answer_key' => false, 'formula_loss' => false, 'prompt_injection' => false],
    ]];
    $port = Mockery::mock(CorpusReleasePort::class);
    $snapshot = (new SyntheticP11LibraryCorpusWitness)->publishReviewedCorpus($command + [
        'source_id' => 'source', 'original_version_id' => 'version', 'original_sha256' => str_repeat('a', 64),
    ]);
    $port->shouldReceive('publishReviewedCorpus')->once()->with($command)->andReturn($snapshot);

    expect((new ResolveCorpusRelease($port))->publish($command))->toBe($snapshot);
});
