<?php

declare(strict_types=1);

use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolNetwork;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->seed(SetScopeLevelsSeeder::class);
    SetScopeLevel::query()->whereIn('key', ['platform', 'region', 'school', 'class', 'network'])->update(['is_active' => true]);
    $this->resolver = app(KbResolverPort::class);
    $this->creator = User::factory()->create();
});

it('reproduces the doc 13 section 2.1 control vector', function (): void {
    $tenant = app(TenantContext::class);
    $fixture = $tenant->runPlatform(function () {
        $country = Country::query()->create(['code' => 'RU', 'name' => 'Russia']);
        $region = Region::query()->create(['code' => 'TA', 'name' => 'Tatarstan', 'country_id' => $country->id]);
        $school = School::factory()->create(['country_id' => $country->id, 'region_id' => $region->id, 'name' => 'Gymnasium 42']);
        $topic = KbTopic::factory()->create(['topic_key' => 'counting-methodology']);

        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E1'), mode: KbEntryMode::Override);
        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E2'), mode: KbEntryMode::Override, ageMin: 5, ageMax: 7);
        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E3'), mode: KbEntryMode::Additive, scopeType: 'org_regions', scopeId: $region->id);
        kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('E4'), mode: KbEntryMode::Override, scopeType: 'org_schools', scopeId: $school->id);

        return compact('region', 'school', 'topic');
    });
    $class = $tenant->runForSchool(
        schoolId: $fixture['school']->id,
        operation: function () use ($fixture) {
            $year = AcademicYear::factory()->create(['school_id' => $fixture['school']->id]);

            return SchoolClass::factory()->create([
                'school_id' => $fixture['school']->id,
                'academic_year_id' => $year->id,
                'name' => '1A',
            ]);
        },
    );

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
    kbPublishedEntry(topic: $topic, creator: $this->creator, content: kbMarker('school'), mode: KbEntryMode::Override, scopeType: 'org_schools', scopeId: School::factory()->create()->id);

    $resolution = $this->resolver->resolve(
        topicId: $topic->id,
        context: new KbContext(scopeIds: [], studentAge: 8),
    );

    expect(kbMarkers($resolution))->toBe(['neutral']);
});

it('resolves a newly activated registry scope level without changing resolver code', function (): void {
    $topic = KbTopic::factory()->create();
    $network = SchoolNetwork::factory()->create();
    SetScopeLevel::query()->where('key', 'network')->update(['resolvers' => ['set', 'kb']]);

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
    $source = file_get_contents(base_path('Modules/ContentStudio/src/Application/Knowledge/KbResolver.php'));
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

function kbMarkers(ContentStudio\Contracts\KbResolution $resolution): array
{
    return array_map(
        callback: fn (array $content): string => (string) $content['sections'][0]['body']['marker'],
        array: $resolution->contents(),
    );
}

function kbPublishedEntry(
    KbTopic $topic,
    User $creator,
    array $content,
    KbEntryMode $mode,
    ?string $scopeType = null,
    ?string $scopeId = null,
    ?int $ageMin = null,
    ?int $ageMax = null,
): KbEntry {
    return KbEntry::factory()->published(moderator: $creator)->create([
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
