<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Infrastructure\Detectors\PublishedWithoutModerationDetector;
use Contingent\Contracts\PrescreenPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('KnowledgeBaseInvariants');

beforeEach(function (): void {
    $this->mock(PrescreenPort::class, function ($mock): void {
        $mock->shouldReceive('start')->andReturn(['verdict' => 'allow']);
    });
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('KnowledgeBaseInvariants inv 61', function (): void {
    it('requires moderation metadata before publication', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $moderator = User::factory()->create();

        $tenant->runFor(TenantKey::platform(), function () use ($actor, $moderator): void {
            $entry = kbInvariantDraftEntry(creator: $actor);
            kbInvariantPublish(entry: $entry, actor: $actor, moderator: $moderator);
            expect($entry->fresh()->moderated_by)->toBe($moderator->id)
                ->and($entry->fresh()->moderated_at)->not->toBeNull();
        });

        expect(kbRunDetector(fn () => app(PublishedWithoutModerationDetector::class)->entryIds()))->toBe([]);
    });

    it('detector lists published rows missing moderation metadata', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $topic = KbTopic::factory()->create();
        $entryId = $tenant->runFor(TenantKey::platform(), function () use ($actor, $topic): string {
            DB::statement('ALTER TABLE kb_entries DROP CONSTRAINT IF EXISTS kb_entries_published_moderation_check');
            $entryId = (string) Str::uuid7();
            DB::table('kb_entries')->insert([
                'id' => $entryId,
                'topic_id' => $topic->id,
                'source_id' => null,
                'scope_type' => null,
                'scope_id' => null,
                'age_min' => null,
                'age_max' => null,
                'mode' => 'additive',
                'version' => 1,
                'content' => json_encode(['schema_version' => 1, 'sections' => []], JSON_THROW_ON_ERROR),
                'status' => KbEntryStatus::Published->value,
                'moderated_by' => null,
                'moderated_at' => null,
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $entryId;
        });

        expect(kbRunDetector(fn () => app(PublishedWithoutModerationDetector::class)->entryIds()))->toBe([$entryId]);

        $tenant->runFor(TenantKey::platform(), function () use ($entryId): void {
            DB::table('kb_entries')->where('id', $entryId)->delete();
            DB::statement("ALTER TABLE kb_entries ADD CONSTRAINT kb_entries_published_moderation_check CHECK (
                status <> 'published' OR (moderated_by IS NOT NULL AND moderated_at IS NOT NULL)
            )");
        });
    });

    it('negative ritual: database check rejects published rows without moderation metadata', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();

        $tenant->runFor(TenantKey::platform(), function () use ($actor): void {
            $entry = kbInvariantDraftEntry(creator: $actor);
            kbInvariantSubmit(entry: $entry, actor: $actor);

            expect(fn () => DB::table('kb_entries')->where('id', $entry->id)->update([
                'status' => KbEntryStatus::Published->value,
                'moderated_by' => null,
                'moderated_at' => null,
            ]))->toThrow(LogicException::class);
        });
    });
});
