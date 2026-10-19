<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Outbox\DeferredIntent;
use Edufy\Outbox\RecordsIntent;
use Illuminate\Support\Str;
use LogicException;

/** FencedConsumer persists this intent with its inbox row; no owner read runs under the delivery lock. */
final readonly class RecordBiometricConsentRevocation implements RecordsIntent
{
    public const KIND = 'ai.biometric_consent.revoked';

    public const CONSUMER = 'ai.biometric_consent';

    public function handle(EventEnvelopeData $event): DeferredIntent
    {
        return $this->intent($event);
    }

    public function intent(EventEnvelopeData $event): DeferredIntent
    {
        if ($event->name !== 'identity.biometric_consent.revoked' || $event->schemaVersion !== 1 || $event->schoolId !== null
            || ! is_string($event->payload['student_id'] ?? null) || ! Str::isUuid($event->payload['student_id'])
            || ! is_string($event->payload['consent_id'] ?? null) || ! Str::isUuid($event->payload['consent_id'])) {
            throw new LogicException('Invalid biometric revocation event.');
        }

        return new DeferredIntent(self::KIND, $event->payload['student_id']);
    }
}
