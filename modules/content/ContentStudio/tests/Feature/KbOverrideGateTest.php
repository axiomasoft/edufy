<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\School\PrescreenPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = app(TenantContext::class);
    $this->actor = User::factory()->create();
    $this->moderator = User::factory()->create();
    $this->mock(PrescreenPort::class, function ($mock): void {
        $mock->shouldReceive('start')->andReturn(['verdict' => 'allow']);
    });
});

it('rejects class override publication when the linked source lacks approved legal status', function (): void {
    $fixture = $this->tenant->runFor(TenantKey::platform(), function (): array {
        $school = School::factory()->create();
        $topic = KbTopic::factory()->create();
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::ModernTextbook->value,
            'legal_status' => KbLegalStatus::Unreviewed->value,
            'created_by' => $this->actor->id,
        ]);

        return compact('school', 'topic', 'source');
    });

    $class = $this->tenant->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture) {
        $year = AcademicYear::factory()->create(['school_id' => $fixture['school']->id]);

        return SchoolClass::factory()->create([
            'school_id' => $fixture['school']->id,
            'academic_year_id' => $year->id,
        ]);
    });

    $this->tenant->runFor(TenantKey::platform(), function () use ($fixture, $class): void {
        $entry = KbEntry::factory()->create([
            'topic_id' => $fixture['topic']->id,
            'source_id' => $fixture['source']->id,
            'scope_type' => 'org_classes',
            'scope_id' => $class->id,
            'mode' => KbEntryMode::Override->value,
            'status' => KbEntryStatus::Draft->value,
            'created_by' => $this->actor->id,
        ]);

        app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $this->actor->id);

        expect(fn () => app(PublishEntry::class)->execute(
            entryId: $entry->id,
            actorId: $this->moderator->id,
            payload: [
                'moderated_by' => $this->moderator->id,
                'moderated_at' => now('UTC')->toIso8601String(),
            ],
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('rejects school override publication when the linked source lacks approved legal status', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $school = School::factory()->create();
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::Hybrid->value,
            'legal_status' => KbLegalStatus::Rejected->value,
            'created_by' => $this->actor->id,
        ]);
        $entry = KbEntry::factory()->create([
            'topic_id' => KbTopic::factory()->create()->id,
            'source_id' => $source->id,
            'scope_type' => 'org_schools',
            'scope_id' => $school->id,
            'mode' => KbEntryMode::Override->value,
            'status' => KbEntryStatus::Draft->value,
            'created_by' => $this->actor->id,
        ]);

        app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $this->actor->id);

        expect(fn () => app(PublishEntry::class)->execute(
            entryId: $entry->id,
            actorId: $this->moderator->id,
            payload: [
                'moderated_by' => $this->moderator->id,
                'moderated_at' => now('UTC')->toIso8601String(),
            ],
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('requires human moderation for school overrides even when moderation metadata is present', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $school = School::factory()->create();
        $entry = KbEntry::factory()->create([
            'topic_id' => KbTopic::factory()->create()->id,
            'scope_type' => 'org_schools',
            'scope_id' => $school->id,
            'mode' => KbEntryMode::Override->value,
            'status' => KbEntryStatus::PendingModeration->value,
            'created_by' => $this->actor->id,
        ]);

        expect(fn () => app(PublishEntry::class)->execute(
            entryId: $entry->id,
            actorId: $this->moderator->id,
            payload: [],
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('does not expose easier publish guards for scoped overrides', function (): void {
    $machine = file_get_contents(base_path('modules/content/ContentStudio/src/Application/Knowledge/Publication/PublicationGuards.php'));
    expect($machine)->not->toBeFalse();
    expect(preg_match('/scope_type|org_classes|org_schools/', (string) $machine))->toBe(0);
});
