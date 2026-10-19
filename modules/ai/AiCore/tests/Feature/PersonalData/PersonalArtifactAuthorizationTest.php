<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->school = SchoolRef::create()->id;
    $this->student = (string) Str::uuid7();
    $this->discipline = (string) Str::uuid7();
    $this->ownerTransactions = [];
    $consents = Mockery::mock(ConsentService::class);
    $consents->shouldReceive('current')->andReturnUsing(function (string $student, string $type, ConsentScope $scope, ?string $school): ?ConsentRecord {
        $this->ownerTransactions[] = DB::transactionLevel();
        expect($student)->toBe($this->student)->and(DB::transactionLevel())->toBe(0);

        return null; // Answered absence retains the existing AI behavior-analysis consent policy.
    });
    $erasure = Mockery::mock(ErasureReviewSource::class);
    $erasure->shouldReceive('requests')->andReturnUsing(function (string $student): array {
        $this->ownerTransactions[] = DB::transactionLevel();
        expect($student)->toBe($this->student)->and(DB::transactionLevel())->toBe(0);

        return [];
    });
    app()->instance(ConsentService::class, $consents);
    app()->instance(ErasureReviewSource::class, $erasure);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('reads current owner facts outside SQL locks before the native profile write and rechecks the next operation', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $profile = app(UpdateKnowledgeMap::class);
        $delta = new KnowledgeRunDelta('fractions', null, 0.5);
        $first = $profile->applyRunResult($this->student, $this->discipline, $delta);
        $checks = count($this->ownerTransactions);
        expect($checks)->toBeGreaterThan(0);
        $second = $profile->applyRunResult($this->student, $this->discipline, $delta);
        expect($second->id)->toBe($first->id)->and(KnowledgeMapEntry::query()->findOrFail($first->id)->sessions_count)->toBe(2)
            ->and(count($this->ownerTransactions))->toBeGreaterThan($checks)
            ->and(array_unique($this->ownerTransactions))->toBe([0]);
    });
});

it('commits prepared context with nested model writes atomically and retires its authorization on rollback', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $profile = app(UpdateKnowledgeMap::class);
        $prepared = $profile->prepare($this->student, $this->discipline, new KnowledgeRunDelta('fractions', null, 0.5));
        $writer = app(PersonalArtifactWriter::class);
        expect(fn () => $writer->write($this->student, $this->school, function () use ($profile, $prepared): void {
            expect(DB::transactionLevel())->toBeGreaterThan(0);
            $profile->applyPrepared($prepared);
            $profile->applyPrepared($prepared);
            throw new RuntimeException('finalization rollback');
        }))->toThrow(RuntimeException::class, 'finalization rollback');
        expect(KnowledgeMapEntry::query()->count())->toBe(0);
        app()->instance(ConsentService::class, new IdentityConsentService);
        expect(fn () => $writer->write($this->student, $this->school, fn () => $profile->applyPrepared($prepared)))->toThrow(CapabilityUnavailable::class)
            ->and(KnowledgeMapEntry::query()->count())->toBe(0);
    });
});

it('refuses caller transactions before any remote read and will not reuse prepared context in another scope', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $profile = app(UpdateKnowledgeMap::class);
        $prepared = $profile->prepare($this->student, $this->discipline, new KnowledgeRunDelta('fractions', null, 0.5));
        expect(fn () => DB::transaction(fn () => $profile->applyRunResult($this->student, $this->discipline, $prepared->delta)))->toThrow(LogicException::class, 'outside a local transaction')
            ->and(fn () => DB::transaction(fn () => app(PersonalArtifactWriter::class)->write($this->student, $this->school, fn () => $profile->applyPrepared($prepared))))->toThrow(LogicException::class, 'outside a local transaction')
            ->and($this->ownerTransactions)->toBe([]);
        $other = SchoolRef::create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $other), function () use ($profile, $prepared): void {
            expect(fn () => $profile->applyPrepared($prepared))->toThrow(LogicException::class, 'scope changed')
                ->and($this->ownerTransactions)->toBe([]);
        });
    });
});

it('does not let a prepared value or a prior successful write authorize a later revoked owner decision', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $profile = app(UpdateKnowledgeMap::class);
        $prepared = $profile->prepare($this->student, $this->discipline, new KnowledgeRunDelta('fractions', null, 0.5));
        $first = $profile->applyPrepared($prepared);
        $world = InteractiveWorld::bind();
        $world->consent((string) Str::uuid7(), $this->student, $this->school, 'ai_behavior_analysis', false);
        expect(fn () => $profile->applyPrepared($prepared))->toThrow(ValidationException::class)
            ->and(KnowledgeMapEntry::query()->findOrFail($first->id)->sessions_count)->toBe(1);
    });
});

it('rejects unsupported scope and nested different-subject authorization before foreign IO', function (): void {
    foreach (['club', 'person', 'ministry'] as $type) {
        app(TenantContext::class)->runFor(new TenantKey($type, (string) Str::uuid7()), function (): void {
            expect(fn () => app(PersonalArtifactWriter::class)->write($this->student, null, fn () => true))->toThrow(LogicException::class);
        });
    }
    expect($this->ownerTransactions)->toBe([]);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $writer = app(PersonalArtifactWriter::class);
        $writer->write($this->student, $this->school, function () use ($writer): void {
            $checks = count($this->ownerTransactions);
            expect(fn () => $writer->write((string) Str::uuid7(), $this->school, fn () => true))->toThrow(LogicException::class, 'outside a local transaction')
                ->and(count($this->ownerTransactions))->toBe($checks);
        });
    });
});
