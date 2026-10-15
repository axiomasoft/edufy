<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\ApplyBiometricConsentRevocations;
use AiCore\Application\Interactive\Consent\RecordBiometricConsentRevocation;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Real commits are required; each case gets a clean run-owned schema rather than leaking committed rows to the next.
uses(ServiceTestCase::class, DatabaseMigrations::class);

function biometricEvent(string $student): EventEnvelopeData
{
    return new EventEnvelopeData((string) Str::uuid7(), 'identity.biometric_consent.revoked', 1, new DateTimeImmutable,
        null, ['type' => 'system', 'id' => null], ['student_id' => $student, 'consent_id' => (string) Str::uuid7()]);
}

/** The generic fenced carrier protocol is tested by outbox; this fixture is its committed consumer work row. */
function biometricIntent(EventEnvelopeData $event, string $state = 'pending'): string
{
    $callable = app(EventRegistry::class)->subscriber(RecordBiometricConsentRevocation::CONSUMER);
    $intent = $callable($event);
    $id = (string) Str::uuid7();
    DB::table('carrier_intents')->insert(['id' => $id, 'event_id' => $event->eventId,
        'consumer_key' => RecordBiometricConsentRevocation::CONSUMER, 'kind' => $intent->kind,
        'state' => $state, 'idempotency_key' => $intent->idempotencyKey, 'created_at' => now()]);

    return $id;
}

beforeEach(function (): void {
    $this->world = InteractiveWorld::bind();
    $this->student = (string) Str::uuid7();
    $this->parent = (string) Str::uuid7();
    $this->school = (string) Str::uuid7();
    $this->world->enroll($this->school, $this->student);
    $this->world->consent($this->parent, $this->student, null, 'ai_video_biometric', false);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('degrades the existing session after receipt commit even when the avatar adapter is down', function (): void {
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $id = biometricIntent(biometricEvent($this->student));
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 1, 'unresolved' => 0]);
    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('confirmed');
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('library_assist');
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 0, 'unresolved' => 0]);
});

it('rechecks the current owner decision when an old revocation arrives after a new grant', function (): void {
    $event = biometricEvent($this->student);
    $this->world->consent($this->parent, $this->student, null, 'ai_video_biometric', true);
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    biometricIntent($event);
    expect(app(ApplyBiometricConsentRevocations::class)->execute()['applied'])->toBe(1);
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('hybrid');
});

it('retains owner failure and interrupted claims as visible operator work without automatic replay', function (string $state): void {
    $id = biometricIntent(biometricEvent($this->student), $state);
    app()->instance(ConsentService::class, new IdentityConsentService);
    $result = app(ApplyBiometricConsentRevocations::class)->execute();
    expect($result)->toBe(['applied' => 0, 'unresolved' => 1]);
    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe($state === 'pending' ? 'uncertain' : 'submitting');
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe($result);
    $this->artisan('ai:consents:apply')->expectsOutput('Applied 0; unresolved 1.')->assertFailed();
})->with(['pending', 'submitting']);

it('rejects malformed or wrong-scope events before creating local effects', function (): void {
    $event = biometricEvent($this->student);
    $wrong = new EventEnvelopeData($event->eventId, $event->name, 1, $event->occurredAt, $this->school, $event->actor, $event->payload);
    expect(fn () => app(RecordBiometricConsentRevocation::class)->intent($wrong))->toThrow(LogicException::class);
    expect(DB::table('carrier_intents')->count())->toBe(0);
});

it('refuses to perform owner IO inside the receipt transaction', function (): void {
    DB::transaction(function (): void {
        expect(fn () => app(ApplyBiometricConsentRevocations::class)->execute())->toThrow(LogicException::class);
    });
});
