<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\RecordBiometricConsentRevocation;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
