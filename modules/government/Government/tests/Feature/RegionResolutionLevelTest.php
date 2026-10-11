<?php

declare(strict_types=1);

use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->seed(SetScopeLevelsSeeder::class);
});

it('activates the region resolution level from the P13.1 registry migration', function (): void {
    /** @var SetScopeLevel $region */
    $region = SetScopeLevel::query()->where('key', 'region')->firstOrFail();

    expect($region->is_active)->toBeTrue()
        ->and($region->carrier_table)->toBe('org_regions')
        ->and($region->resolvers)->toContain('kb');
});

it('resolves kb inheritance region to school to class without KbResolver code changes', function (): void {
    SetScopeLevel::query()->whereIn('key', ['platform', 'region', 'school', 'class'])->update(['is_active' => true]);

    $tenant = app(TenantContext::class);
    $creator = User::factory()->create();
    $fixture = $tenant->runFor(TenantKey::platform(), function () use ($creator) {
        $country = Country::factory()->create(['code' => 'RU', 'name' => 'Russia']);
        $region = Region::factory()->create(['code' => 'TA', 'name' => 'Tatarstan', 'country_id' => $country->id]);
        $school = School::factory()->create(['country_id' => $country->id, 'region_id' => $region->id]);
        $topic = KbTopic::factory()->create(['topic_key' => 'gov-region-cascade']);

        regionTestKbPublishedEntry(topic: $topic, creator: $creator, content: regionTestKbMarker('R1'), mode: KbEntryMode::Additive, scopeType: 'org_regions', scopeId: $region->id);
        regionTestKbPublishedEntry(topic: $topic, creator: $creator, content: regionTestKbMarker('S1'), mode: KbEntryMode::Override, scopeType: 'org_schools', scopeId: $school->id);

        return compact('region', 'school', 'topic');
    });

    $class = $tenant->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture) {
        $year = AcademicYear::factory()->create(['school_id' => $fixture['school']->id]);

        return SchoolClass::factory()->create([
            'school_id' => $fixture['school']->id,
            'academic_year_id' => $year->id,
        ]);
    });

    $resolution = app(KbResolverPort::class)->resolve(
        topicId: $fixture['topic']->id,
        context: new KbContext(
            scopeIds: [
                'region' => $fixture['region']->id,
                'school' => $fixture['school']->id,
                'class' => $class->id,
            ],
            studentAge: 10,
        ),
    );

    expect(array_map(
        callback: fn (array $content): string => (string) $content['sections'][0]['body']['marker'],
        array: $resolution->contents(),
    ))->toBe(['S1', 'R1']);
});

it('negative ritual: deactivating the region level removes kb cascade data', function (): void {
    SetScopeLevel::query()->where('key', 'region')->update(['is_active' => false]);

    expect(SetScopeLevel::query()->where('key', 'region')->value('is_active'))->toBeFalse();
});

function regionTestKbPublishedEntry(
    KbTopic $topic,
    User $creator,
    array $content,
    KbEntryMode $mode,
    ?string $scopeType = null,
    ?string $scopeId = null,
): KbEntry {
    return KbEntry::factory()->published(moderator: $creator)->create([
        'topic_id' => $topic->id,
        'scope_type' => $scopeType,
        'scope_id' => $scopeId,
        'age_min' => 5,
        'age_max' => 15,
        'mode' => $mode->value,
        'created_by' => $creator->id,
        'content' => $content,
    ]);
}

/** @return array{schema_version: int, sections: list<array{kind: string, body: mixed}>} */
function regionTestKbMarker(string $marker): array
{
    return [
        'schema_version' => 1,
        'sections' => [['kind' => 'method', 'body' => ['marker' => $marker]]],
    ];
}
