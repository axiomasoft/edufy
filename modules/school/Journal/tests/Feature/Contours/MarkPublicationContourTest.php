<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
});

/**
 * Rows of one Journal mark event in the school outbox.
 *
 * @return list<array{schema_version: int, actor_type: string, actor_id: string, payload: array<string, mixed>}>
 */
function markPublicationContourEvents(string $schoolId, string $name): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($name): array {
        return DB::table('carrier_outbox')->where('name', $name)->orderBy('id')->get()
            ->map(function (object $row): array {
                $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($payload)) {
                    throw new LogicException('Mark event payload must be an object.');
                }
                ksort($payload);

                return [
                    'schema_version' => (int) $row->schema_version,
                    'actor_type' => (string) $row->actor_type,
                    'actor_id' => (string) $row->actor_id,
                    'payload' => $payload,
                ];
            })->all();
    });
}

it('publishes one contract event for a successful mark record', function (): void {
    $fixture = JournalFixture::make();
    $mark = JournalFixture::run(
        fixture: $fixture,
        operation: fn () => app(MarkWriter::class)->record(input: JournalFixture::input($fixture), actorId: $fixture['teacher']->id),
    );
    $payload = ['mark_id' => $mark->id, 'student_id' => $fixture['student']->id];
    ksort($payload);

    expect(markPublicationContourEvents($fixture['school']->id, 'journal.mark.published'))->toBe([[
        'schema_version' => 1,
        'actor_type' => 'user',
        'actor_id' => $fixture['teacher']->id,
        'payload' => $payload,
    ]]);
});

it('does not publish the mark event when the actor cannot write the subject', function (): void {
    $fixture = JournalFixture::make();
    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $outsider = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $fixture['school']->id, 'user_id' => $outsider->id, 'position' => 'teacher']);
        expect(fn () => app(MarkWriter::class)->record(input: JournalFixture::input($fixture), actorId: $outsider->id))
            ->toThrow(JournalException::class);
    });

    expect(markPublicationContourEvents($fixture['school']->id, 'journal.mark.published'))->toBe([]);
});

it('keeps a single published mark event when that mark is corrected', function (): void {
    $fixture = JournalFixture::make();
    $ids = JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): array {
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($fixture), actorId: $fixture['teacher']->id);
        $correction = app(MarkWriter::class)->correct(markId: $mark->id, value: '4', actorId: $fixture['teacher']->id);

        return ['mark' => $mark->id, 'correction' => $correction->id];
    });
    $published = ['mark_id' => $ids['mark'], 'student_id' => $fixture['student']->id];
    $corrected = ['corrects_mark_id' => $ids['mark'], 'mark_id' => $ids['correction'], 'student_id' => $fixture['student']->id];
    ksort($published);
    ksort($corrected);

    expect(markPublicationContourEvents($fixture['school']->id, 'journal.mark.published'))->toBe([[
        'schema_version' => 1,
        'actor_type' => 'user',
        'actor_id' => $fixture['teacher']->id,
        'payload' => $published,
    ]])->and(markPublicationContourEvents($fixture['school']->id, 'journal.mark.corrected'))->toBe([[
        'schema_version' => 1,
        'actor_type' => 'user',
        'actor_id' => $fixture['teacher']->id,
        'payload' => $corrected,
    ]]);
});
