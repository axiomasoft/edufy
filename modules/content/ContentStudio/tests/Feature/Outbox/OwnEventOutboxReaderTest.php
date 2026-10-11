<?php

declare(strict_types=1);

use ContentStudio\Application\Ports\Platform\EventOutboxReader;
use ContentStudio\Domain\Content\Events\ModuleStatusChanged;
use ContentStudio\Infrastructure\Detectors\IllegalModuleStatusTransitionDetector;
use ContentStudio\Infrastructure\Outbox\OwnEventOutboxReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** P12: the invariant-66 detector reads content's own outbox carrier (no Platform capability). */
function contentOutboxRow(string $name, array $payload, string $occurredAt): void
{
    DB::table('carrier_outbox')->insert([
        'id' => (string) Str::uuid7(),
        'name' => $name,
        'schema_version' => 1,
        'owner_module' => 'contentstudio',
        'actor_type' => 'system',
        'actor_id' => null,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'occurred_at' => $occurredAt,
        'next_attempt_at' => $occurredAt,
        'created_at' => $occurredAt,
        'updated_at' => $occurredAt,
    ]);
}

it('binds the port to the own outbox reader', function (): void {
    expect(app(EventOutboxReader::class))->toBeInstanceOf(OwnEventOutboxReader::class);
});

it('returns payloads of the named own event in occurrence order and ignores other events', function (): void {
    $name = ModuleStatusChanged::name();
    contentOutboxRow($name, ['from_status' => 'scripted', 'to_status' => 'storyboarded'], '2026-10-11 10:00:02+00');
    contentOutboxRow($name, ['from_status' => 'decomposed', 'to_status' => 'scripted'], '2026-10-11 10:00:01+00');
    contentOutboxRow('contentstudio.other.happened', ['x' => 1], '2026-10-11 10:00:00+00');

    expect(app(EventOutboxReader::class)->payloadsByName($name))->toEqual([
        ['from_status' => 'decomposed', 'to_status' => 'scripted'],
        ['from_status' => 'scripted', 'to_status' => 'storyboarded'],
    ]);
});

it('lets the invariant-66 detector count illegal transitions from the own outbox', function (): void {
    $name = ModuleStatusChanged::name();
    contentOutboxRow($name, ['from_status' => 'decomposed', 'to_status' => 'scripted'], '2026-10-11 10:00:01+00');
    contentOutboxRow($name, ['from_status' => 'decomposed', 'to_status' => 'published'], '2026-10-11 10:00:02+00');

    expect(app(IllegalModuleStatusTransitionDetector::class)->violationCount())->toBe(1);
});
