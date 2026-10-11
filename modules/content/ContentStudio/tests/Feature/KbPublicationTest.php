<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Legal\ApproveSource;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\School\PrescreenPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Moderation\Domain\Models\HeldContent;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    app()->forgetInstance(Repository::class);
    app()->forgetInstance(CacheManager::class);
    app()->forgetInstance(KbCacheInvalidator::class);
    $this->tenant = app(TenantContext::class);
    $this->actor = User::factory()->create();
    $this->moderator = User::factory()->create();
    $this->mock(PrescreenPort::class, function ($mock): void {
        $mock->shouldReceive('start')->andReturn(['verdict' => 'allow']);
    });
});

it('rejects publication without moderation metadata via guard and database check', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $entry = kbDraftEntry(creator: $this->actor);
        kbSubmitForModeration(entry: $entry, actor: $this->actor);

        expect(fn () => app(PublishEntry::class)->execute(
            entryId: $entry->id,
            actorId: $this->moderator->id,
            payload: [],
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');

        expect(fn () => DB::table('kb_entries')->where('id', $entry->id)->update([
            'status' => KbEntryStatus::Published->value,
            'moderated_by' => null,
            'moderated_at' => null,
        ]))->toThrow(LogicException::class);
    });
});

it('rejects publication when the legal gate is not cleared', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
            'created_by' => $this->actor->id,
        ]);
        $entry = kbDraftEntry(creator: $this->actor, sourceId: $source->id);
        kbSubmitForModeration(entry: $entry, actor: $this->actor);

        expect(fn () => kbPublishViaFsm(
            entry: $entry,
            actor: $this->actor,
            moderator: $this->moderator,
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('blocks direct status updates outside the kb entry state machine', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $entry = kbDraftEntry(creator: $this->actor);

        expect(fn () => $entry->update(['status' => KbEntryStatus::Published->value]))
            ->toThrow(LogicException::class);

        expect(fn () => DB::table('kb_entries')->where('id', $entry->id)->update(['status' => KbEntryStatus::Published->value]))
            ->toThrow(LogicException::class, 'Прямой UPDATE status вне именованного ребра запрещён.');
    });
});

it('archives the previous published entry atomically when publishing a new version', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $topic = KbTopic::factory()->create();
        $shared = [
            'topic_id' => $topic->id,
            'scope_type' => null,
            'scope_id' => null,
            'age_min' => 8,
            'age_max' => 10,
            'created_by' => $this->actor->id,
            'content' => kbPublicationContent(marker: 'v1'),
        ];

        $first = kbDraftEntry(creator: $this->actor, overrides: $shared);
        kbPublishViaFsm(entry: $first, actor: $this->actor, moderator: $this->moderator);

        $second = kbDraftEntry(creator: $this->actor, overrides: [...$shared, 'content' => kbPublicationContent(marker: 'v2')]);
        kbSubmitForModeration(entry: $second, actor: $this->actor);
        kbPublishViaFsm(entry: $second, actor: $this->actor, moderator: $this->moderator);

        expect($first->fresh()->status)->toBe(KbEntryStatus::Archived)
            ->and($second->fresh()->status)->toBe(KbEntryStatus::Published)
            ->and($second->fresh()->version)->toBe(2)
            ->and(KbEntry::query()->where('topic_id', $topic->id)->where('status', KbEntryStatus::Published)->count())->toBe(1);

        expect(fn () => DB::transaction(function () use ($shared): void {
            $third = kbDraftEntry(creator: $this->actor, overrides: [...$shared, 'content' => kbPublicationContent(marker: 'v3')]);
            kbSubmitForModeration(entry: $third, actor: $this->actor);
            kbPublishViaFsm(entry: $third, actor: $this->actor, moderator: $this->moderator);
            throw new RuntimeException('rollback');
        }))->toThrow(RuntimeException::class);

        expect(KbEntry::query()->where('topic_id', $topic->id)->where('status', KbEntryStatus::Published)->count())->toBe(1)
            ->and($second->fresh()->status)->toBe(KbEntryStatus::Published);
    });
});

it('routes unconfigured prescreen into held moderation without auto publishing', function (): void {
    $this->mock(PrescreenPort::class, function ($mock): void {
        $mock->shouldReceive('start')->andReturn(['verdict' => 'hold', 'unconfigured' => true]);
    });

    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $entry = kbDraftEntry(creator: $this->actor);
        $target = app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $this->actor->id);

        expect($target)->toBe(KbEntryStatus::PendingModeration->value)
            ->and($entry->fresh()->status)->toBe(KbEntryStatus::PendingModeration)
            ->and(HeldContent::query()->where('content_ref', $entry->id)->count())->toBe(1)
            ->and($entry->fresh()->status)->not->toBe(KbEntryStatus::Published);
    });
});

it('runs submit reject prescreen back to draft', function (): void {
    $this->mock(PrescreenPort::class, function ($mock): void {
        $mock->shouldReceive('start')->andReturn(['verdict' => 'reject', 'reasons' => ['unsafe content']]);
    });

    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $entry = kbDraftEntry(creator: $this->actor);
        $target = app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $this->actor->id);

        expect($target)->toBe(KbEntryStatus::Draft->value)
            ->and($entry->fresh()->status)->toBe(KbEntryStatus::Draft);
    });
});

it('publishes through the named edges when legal and moderation gates pass', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
            'created_by' => $this->actor->id,
        ]);
        app(ApproveSource::class)->execute(
            sourceId: $source->id,
            actorId: $this->actor->id,
            payload: kbLegalReviewPayload(publicDomainBasis: 'PD basis on file'),
        );

        $entry = kbDraftEntry(creator: $this->actor, sourceId: $source->id);
        kbPublishViaFsm(entry: $entry, actor: $this->actor, moderator: $this->moderator);

        $published = $entry->fresh();
        expect($published->status)->toBe(KbEntryStatus::Published)
            ->and($published->moderated_by)->toBe($this->moderator->id)
            ->and($published->moderated_at)->not->toBeNull()
            ->and((int) DB::table('kb_entries')->where('status', KbEntryStatus::Published->value)->where(function ($query): void {
                $query->whereNull('moderated_by')->orWhereNull('moderated_at');
            })->count())->toBe(0);
    });
});

it('invalidates resolver cache during publish transition', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $topic = KbTopic::factory()->create(['topic_key' => 'cache-topic']);
        $entry = kbDraftEntry(creator: $this->actor, overrides: ['topic_id' => $topic->id]);
        $generationKey = app(KbCacheKey::class)
            ->topic(topicId: $topic->id).':generation';

        kbPublishViaFsm(entry: $entry, actor: $this->actor, moderator: $this->moderator);

        expect(app(Repository::class)->get($generationKey))->not->toBeNull();
    });
});

/** @param array<string, mixed> $overrides */
function kbDraftEntry(User $creator, array $overrides = [], ?string $sourceId = null): KbEntry
{
    return KbEntry::factory()->create([
        'source_id' => $sourceId,
        'status' => KbEntryStatus::Draft->value,
        'created_by' => $creator->id,
        ...$overrides,
    ]);
}

function kbSubmitForModeration(KbEntry $entry, User $actor): void
{
    app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $actor->id);
    $entry->refresh();
}

function kbPublishViaFsm(KbEntry $entry, User $actor, User $moderator): KbEntry
{
    if ($entry->status === KbEntryStatus::Draft) {
        kbSubmitForModeration(entry: $entry, actor: $actor);
    }

    app(PublishEntry::class)->execute(
        entryId: $entry->id,
        actorId: $moderator->id,
        payload: [
            'moderated_by' => $moderator->id,
            'moderated_at' => now('UTC')->toIso8601String(),
        ],
    );

    return $entry->fresh();
}

/** @return array{schema_version: int, sections: list<array{kind: string, body: mixed}>} */
function kbPublicationContent(string $marker): array
{
    return [
        'schema_version' => 1,
        'sections' => [['kind' => 'method', 'body' => ['marker' => $marker]]],
    ];
}

/** @return array{legal_reviewed_by: string, legal_reviewed_at: string, legal_review_notes: string, public_domain_basis?: string} */
function kbLegalReviewPayload(?string $publicDomainBasis = null): array
{
    $payload = [
        'legal_reviewed_by' => 'External Counsel',
        'legal_reviewed_at' => now()->toIso8601String(),
        'legal_review_notes' => 'Review complete',
    ];

    if ($publicDomainBasis !== null) {
        $payload['public_domain_basis'] = $publicDomainBasis;
    }

    return $payload;
}
