<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiTask;
use Analytics\Application\Digest\DigestSubscriber;
use Analytics\Application\Ports\Platform\SettingsPort;
use Analytics\Domain\Models\ParentDigest;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\ParentVisibility;
use Journal\Tests\Feature\Marks\JournalFixture;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

uses(RefreshDatabase::class)->group('Analytics');

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-16 12:00:00', 'UTC'));
    $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class]);
    foreach ([
        ['jrn.parent_sees_marks_delay_hours', 'int', 0, ['min' => 0, 'max' => 72]],
        ['jrn.dispute_hides_mark_pending_review', 'bool', true, null],
    ] as [$key, $type, $default, $constraints]) {
        SetDefinition::query()->firstOrCreate(['key' => $key], [
            'category' => 'journal',
            'value_type' => $type,
            'default_value' => $default,
            'constraints' => $constraints,
            'scope_levels' => ['school'],
            'description' => 'Fixture P10.7',
            'is_active' => true,
        ]);
    }
});

function digestEvent(string $name, array $fixture, array $payload): EventEnvelopeData
{
    return new EventEnvelopeData(
        eventId: (string) Str::uuid7(),
        name: $name,
        schemaVersion: 1,
        occurredAt: new DateTimeImmutable('2026-09-16 12:00:00 UTC'),
        schoolId: $fixture['school']->id,
        actor: ['type' => 'user', 'id' => $fixture['teacher']->id],
        payload: $payload,
    );
}

it('hides a disputed mark from digest last_mark_at via ParentVisibility', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        app(SettingsPort::class)->put(key: 'jrn.dispute_hides_mark_pending_review', level: 'school', scopeId: $f['school']->id, value: true);
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        $subscriber = app(DigestSubscriber::class);
        $subscriber->handle(event: digestEvent(name: 'journal.mark.published', fixture: $f, payload: [
            'mark_id' => $mark->id,
            'student_id' => $f['student']->id,
        ]));
        $digest = ParentDigest::query()->sole();
        expect($digest->last_mark_at)->not->toBeNull();

        app(DisputeWriter::class)->open(markId: $mark->id, reason: 'Спор', actorId: $f['parent']->id);
        $subscriber->handle(event: digestEvent(name: 'journal.dispute.opened', fixture: $f, payload: [
            'dispute_id' => (string) Str::uuid7(),
            'mark_id' => $mark->id,
            'student_id' => $f['student']->id,
        ]));

        expect(ParentDigest::query()->find($digest->id)->last_mark_at)->toBeNull();
    });
});

it('is idempotent on duplicate event delivery', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        $event = digestEvent(name: 'journal.mark.published', fixture: $f, payload: [
            'mark_id' => $mark->id,
            'student_id' => $f['student']->id,
        ]);
        $subscriber = app(DigestSubscriber::class);
        $subscriber->handle(event: $event);
        $before = ParentDigest::query()->sole()->getAttributes();
        $subscriber->handle(event: $event);
        expect(ParentDigest::query()->sole()->getAttributes())->toBe($before);
    });
});

it('keeps functional unique across two schools and B2C context', function (): void {
    $f = JournalFixture::make();
    $schoolB = School::factory()->create();
    $subscriber = app(DigestSubscriber::class);
    $tenant = app(TenantContext::class);
    foreach ([$f['school']->id, $schoolB->id] as $schoolId) {
        $tenant->runFor(new TenantKey('school', $schoolId), function () use ($f, $subscriber, $schoolId): void {
            $subscriber->handle(event: new EventEnvelopeData(
                eventId: (string) Str::uuid7(),
                name: 'journal.dispute.opened',
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('2026-09-16 12:00:00 UTC'),
                schoolId: $schoolId,
                actor: ['type' => 'user', 'id' => $f['teacher']->id],
                payload: [
                    'dispute_id' => (string) Str::uuid7(),
                    'mark_id' => (string) Str::uuid7(),
                    'student_id' => $f['student']->id,
                ],
            ));
        });
    }
    $tenant->runFor(TenantKey::platform(), function () use ($f, $subscriber): void {
        $subscriber->handle(event: new EventEnvelopeData(
            eventId: (string) Str::uuid7(),
            name: 'journal.dispute.opened',
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('2026-09-16 12:00:00 UTC'),
            schoolId: null,
            actor: ['type' => 'user', 'id' => $f['teacher']->id],
            payload: [
                'dispute_id' => (string) Str::uuid7(),
                'mark_id' => (string) Str::uuid7(),
                'student_id' => $f['student']->id,
            ],
        ));
    });

    expect($tenant->runFor(new TenantKey('school', $f['school']->id), fn (): bool => ParentDigest::query()
        ->where(column: 'school_id', operator: '=', value: $f['school']->id)->exists()))->toBeTrue()
        ->and($tenant->runFor(new TenantKey('school', $schoolB->id), fn (): bool => ParentDigest::query()
            ->where(column: 'school_id', operator: '=', value: $schoolB->id)->exists()))->toBeTrue()
        ->and($tenant->runFor(TenantKey::platform(), fn (): bool => ParentDigest::query()->whereNull(columns: 'school_id')->exists()))->toBeTrue();
});

it('updates parent digest when aicore.task.completed carries a lesson summary artifact', function (): void {
    test()->seed(AiAgentsSeeder::class);
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $agent = app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => AiAgent::query()->where('code', 'lesson_summary')->firstOrFail(),
        );
        $task = AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => 'lesson_summary',
            'school_id' => $f['school']->id,
            'student_id' => $f['student']->id,
            'status' => 'completed',
        ]);
        $summary = AiLessonSummary::factory()->create([
            'school_id' => $f['school']->id,
            'student_id' => $f['student']->id,
            'ai_task_id' => $task->id,
        ]);

        app(DigestSubscriber::class)->handle(event: digestEvent(name: 'aicore.task.completed', fixture: $f, payload: [
            'task_id' => $task->id,
            'agent_code' => 'lesson_summary',
            'credits_cost' => 0,
        ]));

        $digest = ParentDigest::query()->sole();
        expect($digest->parent_id)->toBe($f['parent']->id)
            ->and($digest->student_id)->toBe($f['student']->id)
            ->and($digest->latest_summary_id)->toBe($summary->id)
            ->and($digest->unread_summaries_count)->toBe(1);
    });
});

it('batches ParentVisibility lookups for multiple marks on one digest projection', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $writer = app(MarkWriter::class);
        foreach (['3', '4', '5'] as $value) {
            $writer->record(input: JournalFixture::input($f, value: $value), actorId: $f['teacher']->id);
        }

        $visibility = Mockery::mock(ParentVisibility::class);
        $visibility->shouldReceive('marks')
            ->once()
            ->withArgs(function (array $markIds, string $parentId, DateTimeImmutable $at) use ($f): bool {
                return count($markIds) === 3
                    && $parentId === $f['parent']->id
                    && $at instanceof DateTimeImmutable;
            })
            ->andReturnUsing(static fn (array $markIds): array => array_fill_keys($markIds, true));
        app()->instance(ParentVisibility::class, $visibility);

        app(DigestSubscriber::class)->handle(event: digestEvent(name: 'journal.mark.published', fixture: $f, payload: [
            'mark_id' => (string) Str::uuid7(),
            'student_id' => $f['student']->id,
        ]));

        expect(ParentDigest::query()->exists())->toBeTrue();
        Mockery::close();
    });
});
