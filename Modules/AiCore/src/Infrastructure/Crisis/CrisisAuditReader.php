<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Crisis;

use AiCore\Domain\Models\AiCrisisEvent;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;

final readonly class CrisisAuditReader
{
    public function __construct(private AuditPort|false|null $audit = null) {}

    public function readEvent(
        string $actorId,
        string $actorRole,
        string $schoolId,
        string $eventId,
        callable $read,
        ?string $basis = null,
        ?string $sourceType = null,
    ): mixed {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.crisis.crisisauditreader.readEvent');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Platform\Contracts\AuditPort::class)->sensitiveRead(
            record: new AuditRecord(
                action: 'aicore.crisis_event.read',
                actorId: $actorId,
                actorRole: $actorRole,
                panel: 'app',
                schoolId: $schoolId,
                accessKind: 'read',
                objectType: 'ai_crisis_events',
                objectId: $eventId,
                payload: array_filter([
                    'basis' => $basis,
                    'source_type' => $sourceType,
                ], fn (mixed $value): bool => is_string($value) && $value !== ''),
            ),
            read: $read,
        );
    }

    public function readFragment(
        string $actorId,
        string $actorRole,
        string $schoolId,
        string $eventId,
        callable $read,
        ?string $basis = null,
        ?string $sourceType = null,
    ): mixed {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.crisis.crisisauditreader.readFragment');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Platform\Contracts\AuditPort::class)->sensitiveRead(
            record: new AuditRecord(
                action: 'aicore.crisis_event.transcript.read',
                actorId: $actorId,
                actorRole: $actorRole,
                panel: 'app',
                schoolId: $schoolId,
                accessKind: 'read',
                objectType: 'ai_crisis_events',
                objectId: $eventId,
                payload: array_filter([
                    'field' => 'transcript_fragment',
                    'basis' => $basis,
                    'source_type' => $sourceType,
                ], fn (mixed $value): bool => is_string($value) && $value !== ''),
            ),
            read: $read,
        );
    }

    public function find(string $eventId): ?AiCrisisEvent
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.crisis.crisisauditreader.find');
        return AiCrisisEvent::query()->whereKey($eventId)->first();
    }
}
