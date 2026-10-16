<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Crisis;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;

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
        OwnerAdmission::require('ai.infrastructure.crisis.crisisauditreader.readEvent');

        return OwnerAdmission::resolve($this->audit, AuditPort::class)->sensitiveRead(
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
        OwnerAdmission::require('ai.infrastructure.crisis.crisisauditreader.readFragment');

        return OwnerAdmission::resolve($this->audit, AuditPort::class)->sensitiveRead(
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

    public function find(string $eventId, bool $metadataOnly = false): ?AiCrisisEvent
    {
        OwnerAdmission::require('ai.infrastructure.crisis.crisisauditreader.find');

        return AiCrisisEvent::query()->whereKey($eventId)->first(
            $metadataOnly ? ['id', 'student_id', 'source_type'] : ['*'],
        );
    }
}
