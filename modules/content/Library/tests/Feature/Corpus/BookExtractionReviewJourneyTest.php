<?php

declare(strict_types=1);

use DomainException;
use Illuminate\Support\Facades\DB;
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

it('rejects answer-key or unreviewed fragments and enforces SQL transaction guard in Library', function (): void {
    $witness = new SyntheticP11LibraryCorpusWitness;
    app()->instance(CorpusReleasePort::class, $witness);

    $service = app(ResolveCorpusRelease::class);

    $cmd = [
        'release_id' => '0195LIB0-0000-7000-8000-000000004101',
        'source_id' => '01950000-0000-7000-8000-000000004102',
        'original_version_id' => '01950000-0000-7000-8000-000000004103',
        'original_sha256' => str_repeat('b', 64),
        'subject_review_completed' => true,
        'fragments' => [
            ['section_index' => 0, 'text' => 'Ответы к задачам', 'review_status' => 'approved', 'answer_key' => true],
        ],
    ];

    expect(fn () => DB::transaction(fn () => $service->publish($cmd)))
        ->toThrow(DomainException::class, 'must not run inside an active SQL transaction');

    expect(fn () => $service->publish($cmd))
        ->toThrow(DomainException::class, 'Unreviewed, answer-key, formula-loss, or prompt-injection fragment cannot be sealed');
});
