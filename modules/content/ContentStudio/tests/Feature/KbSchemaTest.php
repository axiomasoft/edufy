<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Domain\Knowledge\ValueObjects\KbContentEnvelope;
use Identity\Domain\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the four kb domain tables with their database constraints', function (): void {
    foreach (['kb_sources', 'kb_topics', 'kb_entries', 'kb_pretraining_completions'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'kb_sources_source_type_domain',
            'kb_sources_legal_status_domain',
            'kb_sources_edition_kind_domain',
            'kb_topics_default_age_domain',
            'kb_entries_mode_domain',
            'kb_entries_status_domain',
            'kb_entries_age_domain',
            'kb_entries_scope_sync',
            'kb_entries_published_moderation_check',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(9);

    $indexes = collect(DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'kb_entries'"))
        ->pluck('indexname');

    expect($indexes)->toContain('kb_entries_published_scope_uniq');
    expect(grepOrgRegionsInKbMigrations())->toBe(0);
});

it('rejects a second published entry for the same topic scope and age range', function (): void {
    $topic = KbTopic::factory()->create();
    $creator = User::factory()->create();
    $moderator = User::factory()->create();
    $attributes = [
        'topic_id' => $topic->id,
        'scope_type' => null,
        'scope_id' => null,
        'age_min' => 10,
        'age_max' => 12,
        'status' => KbEntryStatus::Published->value,
        'moderated_by' => $moderator->id,
        'moderated_at' => now('UTC'),
        'created_by' => $creator->id,
        'content' => validKbContent(),
    ];

    KbEntry::factory()->create($attributes);

    expect(fn () => DB::transaction(fn () => KbEntry::factory()->create($attributes)))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('allows draft and archived entries alongside a published kb entry for the same scope', function (): void {
    $topic = KbTopic::factory()->create();
    $creator = User::factory()->create();
    $moderator = User::factory()->create();
    $shared = [
        'topic_id' => $topic->id,
        'scope_type' => null,
        'scope_id' => null,
        'age_min' => 10,
        'age_max' => 12,
        'created_by' => $creator->id,
        'content' => validKbContent(),
    ];

    KbEntry::factory()->create([...$shared, 'status' => KbEntryStatus::Published->value, 'moderated_by' => $moderator->id, 'moderated_at' => now('UTC')]);
    KbEntry::factory()->create([...$shared, 'status' => KbEntryStatus::Draft->value]);
    KbEntry::factory()->create([...$shared, 'status' => KbEntryStatus::Archived->value]);

    expect(KbEntry::query()->where('topic_id', $topic->id)->count())->toBe(3);
});

it('rejects kb entry content without schema_version via the envelope validator', function (): void {
    expect(fn () => KbContentEnvelope::fromArray(['sections' => []]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => KbEntry::factory()->create(['content' => ['sections' => [['kind' => 'x', 'body' => []]]]]))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces unique pretraining completion per student and topic', function (): void {
    $student = User::factory()->create();
    $topic = KbTopic::factory()->create();

    KbPretrainingCompletion::factory()->create([
        'student_id' => $student->id,
        'topic_id' => $topic->id,
    ]);

    expect(fn () => KbPretrainingCompletion::factory()->create([
        'student_id' => $student->id,
        'topic_id' => $topic->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('rolls back and reapplies the ContentStudio kb migration path', function (): void {
    $aiSessionRollbackPaths = [
        'modules/ai/AiCore/database/migrations/2026_09_22_080010_add_disclosure_to_ai_sessions_table.php',
        'modules/ai/AiCore/database/migrations/2026_09_21_170030_add_ai_session_fk_to_ai_crisis_events_table.php',
        'modules/ai/AiCore/database/migrations/2026_09_21_170020_create_ai_vlm_results_table.php',
        'modules/ai/AiCore/database/migrations/2026_09_21_170010_create_ai_sessions_table.php',
    ];
    $kbTopicFkPath = 'modules/ai/AiCore/database/migrations/2026_09_19_100080_add_kb_topic_id_to_idt_knowledge_map.php';
    $path = 'modules/content/ContentStudio/database/migrations';

    foreach ($aiSessionRollbackPaths as $sessionPath) {
        expect(Artisan::call('migrate:rollback', ['--path' => $sessionPath, '--force' => true]))->toBe(0);
    }
    expect(Artisan::call('migrate:rollback', ['--path' => $kbTopicFkPath, '--force' => true]))->toBe(0);
    expect(Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]))->toBe(0);
    expect(Schema::hasTable('kb_entries'))->toBeFalse();

    expect(Artisan::call('migrate', ['--path' => $path, '--force' => true]))->toBe(0);
    expect(Artisan::call('migrate', ['--path' => $kbTopicFkPath, '--force' => true]))->toBe(0);
    foreach (array_reverse($aiSessionRollbackPaths) as $sessionPath) {
        expect(Artisan::call('migrate', ['--path' => $sessionPath, '--force' => true]))->toBe(0);
    }
    expect(Schema::hasTable('kb_entries'))->toBeTrue();
});

/** @return array{schema_version: int, sections: list<array{kind: string, body: mixed}>} */
function validKbContent(): array
{
    return KbContentEnvelope::fromArray([
        'schema_version' => 1,
        'sections' => [['kind' => 'method', 'body' => ['text' => 'probe']]],
    ])->toArray();
}

function grepOrgRegionsInKbMigrations(): int
{
    $count = 0;
    foreach (glob(base_path('modules/content/ContentStudio/database/migrations/*.php')) ?: [] as $file) {
        if (str_contains($file, 'allow_kb_region_scope')) {
            continue;
        }

        $contents = file_get_contents($file);
        if ($contents !== false && str_contains($contents, 'org_regions')) {
            $count++;
        }
    }

    return $count;
}
