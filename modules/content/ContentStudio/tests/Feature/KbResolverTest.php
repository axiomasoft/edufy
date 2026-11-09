<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\KbResolver;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolution;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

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
});

it('reproduces the doc 13 section 2.1 control vector', function (): void {
    $tenant = app(TenantContext::class);
    $fixture = $tenant->runFor(TenantKey::platform(), function () {
        $region = (object) ['id' => (string) Str::uuid7()];
        $school = (object) ['id' => (string) Str::uuid7()];
        $topic = KbTopic::factory()->create(['topic_key' => 'counting-methodology']);

        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E1'), mode: KbEntryMode::Override);
        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E2'), mode: KbEntryMode::Override, ageMin: 5, ageMax: 7);
        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E3'), mode: KbEntryMode::Additive, scopeType: 'org_regions', scopeId: $region->id);
        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E4'), mode: KbEntryMode::Override, scopeType: 'org_schools', scopeId: $school->id);

        return compact('region', 'school', 'topic');
    });
    $class = (object) ['id' => (string) Str::uuid7()];

    $resolution = $this->resolver->resolve(
        topicId: $fixture['topic']->id,
        context: new KbContext(
            scopeIds: [
                'region' => $fixture['region']->id,
                'school' => $fixture['school']->id,
                'class' => $class->id,
            ],
            studentAge: 6,
        ),
    );

    expect(kbMarkers($resolution))->toBe(['E4', 'E3'])
        ->and($resolution->entries[0]->matchedScope)->toBe('school')
        ->and($resolution->entries[0]->mode)->toBe(KbEntryMode::Override->value)
        ->and($resolution->entries[1]->matchedScope)->toBe('region')
        ->and($resolution->entries[1]->mode)->toBe(KbEntryMode::Additive->value);
});

it('prefers a narrower platform age override when no school override exists', function (): void {
    $topic = KbTopic::factory()->create();
    kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E1'), mode: KbEntryMode::Override);
    kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E2'), mode: KbEntryMode::Override, ageMin: 5, ageMax: 7);

    $resolution = $this->resolver->resolve(
        topicId: $topic->id,
        context: new KbContext(scopeIds: [], studentAge: 6),
    );

    expect(kbMarkers($resolution))->toBe(['E2'])
        ->and($resolution->entries[0]->matchedByAge)->toBeTrue();
});

it('supports age-only context without geo scopes', function (): void {
    $topic = KbTopic::factory()->create();
    kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('neutral'), mode: KbEntryMode::Override);
    kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('school'), mode: KbEntryMode::Override, scopeType: 'org_schools', scopeId: (string) Str::uuid7());

    $resolution = $this->resolver->resolve(
        topicId: $topic->id,
        context: new KbContext(scopeIds: [], studentAge: 8),
    );

    expect(kbMarkers($resolution))->toBe(['neutral']);
});

it('resolves a newly activated registry scope level without changing resolver code', function (): void {
    $topic = KbTopic::factory()->create();
    $network = (object) ['id' => (string) Str::uuid7()];
    app(ScopeLevelRegistry::class)->network = true;

    kbPublishedEntry(
        topic: $topic,
        creator: $this->creator,
        content: kbMarker('network'),
        mode: KbEntryMode::Additive,
        scopeType: 'org_school_networks',
        scopeId: $network->id,
    );

    $resolution = $this->resolver->resolve(
        topicId: $topic->id,
        context: new KbContext(scopeIds: ['network' => $network->id], studentAge: 10),
    );

    expect(kbMarkers($resolution))->toBe(['network'])
        ->and($resolution->entries[0]->matchedScope)->toBe('network');
});

it('does not hardcode scope level literals in the resolver implementation', function (): void {
    $source = file_get_contents((new ReflectionClass(KbResolver::class))->getFileName());
    expect($source)->not->toBeFalse();
    expect(preg_match("/'(platform|school|class|region)'/", (string) $source))->toBe(0);
});

/** @return array{schema_version: int, sections: list<array{kind: string, body: mixed}>} */
function kbMarker(string $marker): array
{
    return [
        'schema_version' => 1,
        'sections' => [['kind' => 'method', 'body' => ['marker' => $marker]]],
    ];
}

function kbMarkers(KbResolution $resolution): array
{
    return array_map(
        callback: fn (array $content): string => (string) $content['sections'][0]['body']['marker'],
        array: $resolution->contents(),
    );
}

function kbPublishedEntry(
    KbTopic $topic,
    object $creator,
    array $content,
    KbEntryMode $mode,
    ?string $scopeType = null,
    ?string $scopeId = null,
    ?int $ageMin = null,
    ?int $ageMax = null,
): KbEntry {
    return publishKbOwnerEntry([
        'topic_id' => $topic->id,
        'scope_type' => $scopeType,
        'scope_id' => $scopeId,
        'age_min' => $ageMin,
        'age_max' => $ageMax,
        'mode' => $mode->value,
        'created_by' => $creator->id,
        'content' => $content,
    ]);
}
