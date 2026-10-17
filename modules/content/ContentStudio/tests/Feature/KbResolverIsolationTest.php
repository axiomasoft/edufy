<?php

declare(strict_types=1);

use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Tests\Support\KbOwnerFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/KbOwnerFixture.php';

uses(ServiceTestCase::class, KbOwnerFixture::class)->group('k1-real');

// Foreign scope/account IDs and scope precedence are named port/reference fixtures; no foreign provider is loaded.

afterEach(function (): void {
    $this->restoreKbOwner();
});

beforeEach(function (): void {
    $this->connectKbOwner();
    $this->enableKbComponentCapabilities();
    config(['cache.default' => 'array']);
    $this->resolver = app(KbResolverPort::class);
    $this->creator = (object) ['id' => '01920000-0000-7000-8000-0000000000b1'];
    $this->topic = KbTopic::factory()->create();
    $this->schoolA = (object) ['id' => (string) Str::uuid7()];
    $this->schoolB = (object) ['id' => (string) Str::uuid7()];
});

it('does not leak school scoped entries across school contexts', function (): void {
    KbEntry::factory()->published(moderator: $this->creator)->create([
        'topic_id' => $this->topic->id,
        'scope_type' => 'org_schools',
        'scope_id' => $this->schoolA->id,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['school' => 'A']]]],
    ]);
    KbEntry::factory()->published(moderator: $this->creator)->create([
        'topic_id' => $this->topic->id,
        'scope_type' => 'org_schools',
        'scope_id' => $this->schoolA->id,
        'age_min' => 10,
        'age_max' => 12,
        'mode' => KbEntryMode::Additive->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['school' => 'A-add']]]],
    ]);

    $resolution = $this->resolver->resolve(
        topicId: $this->topic->id,
        context: new KbContext(scopeIds: ['school' => $this->schoolB->id], studentAge: 12),
    );

    expect($resolution->entries)->toBeEmpty();
});

it('does not serve cached school A entries to school B after school A was resolved first', function (): void {
    KbEntry::factory()->published(moderator: $this->creator)->create([
        'topic_id' => $this->topic->id,
        'scope_type' => 'org_schools',
        'scope_id' => $this->schoolA->id,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['school' => 'A']]]],
    ]);

    $schoolAContext = new KbContext(scopeIds: ['school' => $this->schoolA->id], studentAge: 12);
    $schoolBContext = new KbContext(scopeIds: ['school' => $this->schoolB->id], studentAge: 12);

    expect($this->resolver->resolve(topicId: $this->topic->id, context: $schoolAContext)->entries)->toHaveCount(1);
    expect($this->resolver->resolve(topicId: $this->topic->id, context: $schoolBContext)->entries)->toBeEmpty();
});
