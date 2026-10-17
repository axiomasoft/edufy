<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

require_once __DIR__.'/../Support/KbOwnerFixture.php';

uses(ServiceTestCase::class, KbOwnerFixture::class)->group('k1-real');

// Foreign scope/account IDs and scope precedence are named port/reference fixtures; no foreign provider is loaded.

afterEach(function (): void {
    $this->restoreKbOwner();
});

beforeEach(function (): void {
    $this->connectKbOwner();
    $this->enableKbComponentCapabilities();
    app()->instance(PublicationPrescreen::class, new KbPrescreenFixture);
    config(['cache.default' => 'array']);
    $this->resolver = app(KbResolverPort::class);
    $this->creator = (object) ['id' => '01920000-0000-7000-8000-0000000000b1'];
    $this->topic = KbTopic::factory()->create();
});

it('invalidates cached resolution after immutable replacement publication commits', function (): void {
    $entry = publishKbOwnerEntry([
        'topic_id' => $this->topic->id,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 1]]]],
    ]);

    $context = new KbContext(scopeIds: [], studentAge: 7);
    expect($this->resolver->resolve(topicId: $this->topic->id, context: $context)->contents()[0]['sections'][0]['body']['v'])->toBe(1);

    app()->instance(PublicationPrescreen::class, new KbPrescreenFixture);
    $replacement = KbEntry::factory()->create(['topic_id' => $this->topic->id, 'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id, 'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 2]]]]]);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($replacement): void {
        app(SubmitEntry::class)->execute($replacement->id, $this->creator->id);
        app(PublishEntry::class)->execute($replacement->id, $this->creator->id,
            ['moderated_by' => $this->creator->id, 'moderated_at' => now()->toIso8601String()]);
    });
    expect($entry->fresh()->status)->toBe(KbEntryStatus::Archived);

    expect($this->resolver->resolve(topicId: $this->topic->id, context: $context)->contents()[0]['sections'][0]['body']['v'])->toBe(2);
});

it('does not reuse cache entries when age is omitted from the context key', function (): void {
    publishKbOwnerEntry([
        'topic_id' => $this->topic->id,
        'mode' => KbEntryMode::Override->value,
        'created_by' => $this->creator->id,
        'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 'all-ages']]]],
    ]);
    publishKbOwnerEntry([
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
