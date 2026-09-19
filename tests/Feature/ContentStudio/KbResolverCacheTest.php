<?php

declare(strict_types=1);

use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->seed(SetScopeLevelsSeeder::class);
    SetScopeLevel::query()->where('key', 'platform')->update(['is_active' => true]);
    $this->resolver = app(KbResolverPort::class);
    $this->creator = User::factory()->create();
    $this->topic = KbTopic::factory()->create();
});

it('invalidates cached resolution in the same transaction as a published entry change', function (): void {
    $entry = KbEntry::factory()->published(moderator: $this->creator)->create([
        'topic_id' => $this->topic->id,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 1]]]],
    ]);

    $context = new KbContext(scopeIds: [], studentAge: 7);
    expect($this->resolver->resolve(topicId: $this->topic->id, context: $context)->contents()[0]['sections'][0]['body']['v'])->toBe(1);

    DB::transaction(function () use ($entry): void {
        $entry->update(['content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 2]]]]]);
    });

    expect($this->resolver->resolve(topicId: $this->topic->id, context: $context)->contents()[0]['sections'][0]['body']['v'])->toBe(2);
});

it('does not reuse cache entries when age is omitted from the context key', function (): void {
    KbEntry::factory()->published(moderator: $this->creator)->create([
        'topic_id' => $this->topic->id,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 'all-ages']]]],
    ]);
    KbEntry::factory()->published(moderator: $this->creator)->create([
        'topic_id' => $this->topic->id,
        'age_min' => 5,
        'age_max' => 7,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 'young']]]],
    ]);

    $young = $this->resolver->resolve(topicId: $this->topic->id, context: new KbContext(scopeIds: [], studentAge: 6));
    $neutral = $this->resolver->resolve(topicId: $this->topic->id, context: new KbContext(scopeIds: [], studentAge: null));

    expect($young->contents()[0]['sections'][0]['body']['v'])->toBe('young')
        ->and($neutral->contents()[0]['sections'][0]['body']['v'])->toBe('all-ages');
});
