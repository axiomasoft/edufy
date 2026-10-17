<?php

declare(strict_types=1);

use AiCore\Application\Crisis\ApplyCrisisInboxReceipt;
use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use AiCore\Infrastructure\Detectors\CrisisEventWithoutNotificationDetector;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\TransportPublicationFixture;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class)->group('k1-real');

require_once dirname(__DIR__, 6).'/tools/testing/TransportPublicationFixture.php';

const AI_CRISIS_STUDENT = '01920000-0000-7000-8000-0000000000b1';
const AI_CRISIS_PARENT = '01920000-0000-7000-8000-0000000000b2';

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->school = (string) Str::uuid7();
    AiPolicy::forSchool($this->school);
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('notifications');
    $this->crisisId = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(CrisisReporter::class)->report(new CrisisReportData(
        studentId: AI_CRISIS_STUDENT, schoolId: $this->school, triggerSource: 'synthetic_test', category: 'self_harm',
        actionTaken: 'notify_staff', transcriptFragment: 'private fragment', sourceType: 'synthetic', sourceRef: (string) Str::uuid7(),
    )));
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function aiCrisisReceipt(?array $changes = null, ?string $school = null, int $version = 1): EventEnvelopeData
{
    $crisis = AiCrisisEvent::query()->findOrFail(test()->crisisId);

    return new EventEnvelopeData((string) Str::uuid7(), 'notifications.crisis.inbox_delivered', $version, new DateTimeImmutable,
        $school ?? test()->school, ['type' => 'system', 'id' => null], array_replace([
            'source_event_id' => $crisis->notification_source_event_id, 'crisis_event_id' => $crisis->id,
            'student_id' => AI_CRISIS_STUDENT, 'parent_recipient_ids' => [AI_CRISIS_PARENT], 'channel' => 'inapp',
            'inbox_recorded_at' => now()->format('Y-m-d\TH:i:s.uP'),
        ], $changes ?? []));
}

function aiReceiveCrisisReceipt(EventEnvelopeData $receipt, int $expected = 1): void
{
    TransportPublicationFixture::publish(event: $receipt, producer: 'notifications', consumer: ApplyCrisisInboxReceipt::CONSUMER);
    expect(app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, limit: 1))->toBe($expected);
}

it('persists factual source types and one local signal without certifying prescreen handoff or delivery', function (string $source): void {
    expect(CrisisSourceType::factualPrescreenValues())->toBe(['chatom_message', 'msg_held_message', 'sockit_post']);
    $id = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(CrisisReporter::class)->report(new CrisisReportData(
        studentId: AI_CRISIS_STUDENT, schoolId: $this->school, triggerSource: 'prescreen_fork', category: 'self_harm',
        actionTaken: 'notify_staff', sourceType: $source, sourceRef: 'post-ref-42',
    )));
    $crisis = AiCrisisEvent::query()->findOrFail($id);
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('ai_runtime')
        ->and($crisis->source_type)->toBe($source)->and($crisis->source_ref)->toBe('post-ref-42')
        ->and(AiCrisisEvent::query()->whereIn('source_type', CrisisSourceType::factualPrescreenValues())->count())->toBe(1)
        ->and($crisis->notification_school_id)->toBe($this->school)
        ->and(DB::table('carrier_outbox')->where('id', $crisis->notification_source_event_id)->where('name', 'aicore.crisis.detected')->count())->toBe(1)
        ->and($crisis->parent_notified_at)->toBeNull()->and($crisis->notification_receipt_event_id)->toBeNull();
})->with(['chatom_message', 'msg_held_message', 'sockit_post']);

it('binds the detection source and school without certifying its own queued outbox', function (): void {
    $crisis = AiCrisisEvent::query()->findOrFail($this->crisisId);
    $source = DB::table('carrier_outbox')->where('id', $crisis->notification_source_event_id)->sole();
    expect($crisis->notification_school_id)->toBe($this->school)->and($source->name)->toBe('aicore.crisis.detected')
        ->and($source->origin_scope_type)->toBe('school')->and($source->origin_scope_id)->toBe($this->school)
        ->and(json_decode($source->payload, true, flags: JSON_THROW_ON_ERROR))->toEqual(['crisis_event_id' => $crisis->id, 'student_id' => AI_CRISIS_STUDENT])
        ->and($crisis->parent_notified_at)->toBeNull()->and($crisis->notification_receipt_event_id)->toBeNull()
        ->and(app(CrisisSlaMetrics::class)->elapsedMinutes($crisis))->toBeNull();
});

it('commits the native owner receipt timestamp with its fenced inbox once and survives duplicate facts', function (): void {
    $receipt = aiCrisisReceipt();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('ai_runtime');
    aiReceiveCrisisReceipt($receipt);
    $saved = AiCrisisEvent::query()->findOrFail($this->crisisId);
    $confirmed = $saved->parent_notified_at;
    expect($confirmed)->not->toBeNull()->and($saved->notification_receipt_event_id)->toBe($receipt->eventId)
        ->and(OwnerRuntimeFixture::deliveries($receipt->eventId)[0]->state)->toBe('completed')
        ->and(DB::table('carrier_inbox')->where('event_id', $receipt->eventId)->where('consumer_key', ApplyCrisisInboxReceipt::CONSUMER)->count())->toBe(1)
        ->and(app(CrisisSlaMetrics::class)->elapsedMinutes($saved))->not->toBeNull()
        ->and(app(CrisisSlaMetrics::class)->isBreached($saved, $this->school))->toBeFalse();
    $this->travel(30)->seconds();
    aiReceiveCrisisReceipt($receipt, expected: 0);
    aiReceiveCrisisReceipt(aiCrisisReceipt());
    expect(AiCrisisEvent::query()->findOrFail($this->crisisId)->parent_notified_at->equalTo($confirmed))->toBeTrue()
        ->and(AiCrisisEvent::query()->findOrFail($this->crisisId)->notification_receipt_event_id)->toBe($receipt->eventId);
});

it('retains mismatched malformed or unsupported receipts without a timestamp inbox or ACK', function (string $invalid): void {
    $changes = match ($invalid) {
        'source' => ['source_event_id' => (string) Str::uuid7()],
        'student' => ['student_id' => AI_CRISIS_PARENT],
        'crisis' => ['crisis_event_id' => (string) Str::uuid7()],
        'parents' => ['parent_recipient_ids' => []],
        'channel' => ['channel' => 'push'],
        'datetime' => ['inbox_recorded_at' => 'not-a-time'],
        'extra' => ['transcript_fragment' => 'must not be accepted'],
        default => [],
    };
    $receipt = aiCrisisReceipt(changes: $changes, school: $invalid === 'school' ? (string) Str::uuid7() : null,
        version: $invalid === 'version' ? 2 : 1);
    if ($invalid === 'platform') {
        $receipt = new EventEnvelopeData($receipt->eventId, $receipt->name, 1, $receipt->occurredAt, null, $receipt->actor, $receipt->payload);
    }
    aiReceiveCrisisReceipt($receipt);
    $current = AiCrisisEvent::query()->findOrFail($this->crisisId);
    expect($current->parent_notified_at)->toBeNull()->and($current->notification_receipt_event_id)->toBeNull()
        ->and(DB::table('carrier_inbox')->where('event_id', $receipt->eventId)->count())->toBe(0)
        ->and(OwnerRuntimeFixture::deliveries($receipt->eventId)[0]->state)->not->toBe('completed');
})->with(['source', 'student', 'crisis', 'parents', 'channel', 'datetime', 'extra', 'school', 'version', 'platform']);

it('requires a saved source binding and never treats a legacy timestamp as confirmed delivery', function (): void {
    $legacy = AiCrisisEvent::factory()->create(['student_id' => AI_CRISIS_STUDENT, 'parent_notified_at' => now()]);
    expect(app(CrisisSlaMetrics::class)->elapsedMinutes($legacy))->toBeNull()
        ->and(app(CrisisEventWithoutNotificationDetector::class)->eventIds())->toContain($legacy->id);
    $receipt = aiCrisisReceipt(['crisis_event_id' => $legacy->id]);
    aiReceiveCrisisReceipt($receipt);
    expect($legacy->refresh()->notification_receipt_event_id)->toBeNull()
        ->and(DB::table('carrier_inbox')->where('event_id', $receipt->eventId)->count())->toBe(0);
});

it('cannot forge the Notifications sender using the AI runtime credential', function (): void {
    $receipt = aiCrisisReceipt();
    try {
        DB::selectOne(Relay::APPEND_SQL, ['notifications', $receipt->eventId, $receipt->name, 1,
            '{"ai.crisis_receipt"}', json_encode($receipt->payload, JSON_THROW_ON_ERROR), null, null, now(), 'system', null, $this->school, false]);
        $this->fail('AI runtime forged a Notifications receipt.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0] ?? null)->toBe('42501');
    }
    expect(AiCrisisEvent::query()->findOrFail($this->crisisId)->parent_notified_at)->toBeNull()
        ->and(DB::table('carrier_inbox')->where('event_id', $receipt->eventId)->count())->toBe(0);
});
