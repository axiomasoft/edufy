<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use Illuminate\Support\Collection;

final readonly class ReadCrisisEvent
{
    public function __construct(private CrisisAuditReader|false|null $audit = null) {}

    public function readEvent(
        string $actorId,
        string $actorRole,
        string $schoolId,
        string $eventId,
        ?string $basis = null,
    ): ?AiCrisisEvent {
        $event = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \AiCore\Infrastructure\Crisis\CrisisAuditReader::class)->readEvent(
            actorId: $actorId,
            actorRole: $actorRole,
            schoolId: $schoolId,
            eventId: $eventId,
            read: fn (): ?AiCrisisEvent => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \AiCore\Infrastructure\Crisis\CrisisAuditReader::class)->find(eventId: $eventId),
            basis: $basis,
        );

        return $event instanceof AiCrisisEvent ? $event : null;
    }

    public function readFragment(
        string $actorId,
        string $actorRole,
        string $schoolId,
        string $eventId,
        ?string $basis = null,
    ): ?string {
        $fragment = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \AiCore\Infrastructure\Crisis\CrisisAuditReader::class)->readFragment(
            actorId: $actorId,
            actorRole: $actorRole,
            schoolId: $schoolId,
            eventId: $eventId,
            read: function () use ($eventId): ?string {
                $event = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \AiCore\Infrastructure\Crisis\CrisisAuditReader::class)->find(eventId: $eventId);

                return $event?->transcript_fragment;
            },
            basis: $basis,
        );

        return is_string($fragment) ? $fragment : null;
    }

    /** @return Collection<int, AiCrisisEvent> */
    public function readReviewQueue(string $actorId, string $actorRole, string $schoolId, int $limit = 100): Collection
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.readcrisisevent.readReviewQueue');
        $ids = AiCrisisEvent::query()
            ->whereNull('reviewed_at')
            ->orderBy('detected_at')
            ->limit($limit)
            ->pluck('id');

        return $ids->map(function (mixed $id) use ($actorId, $actorRole, $schoolId): ?AiCrisisEvent {
            if (! is_string($id)) {
                return null;
            }

            $event = $this->readEvent(
                actorId: $actorId,
                actorRole: $actorRole,
                schoolId: $schoolId,
                eventId: $id,
                basis: 'review_queue',
            );
            if ($event !== null) {
                $this->readFragment(
                    actorId: $actorId,
                    actorRole: $actorRole,
                    schoolId: $schoolId,
                    eventId: $id,
                    basis: 'review_queue',
                );
            }

            return $event;
        })->filter(fn (mixed $event): bool => $event instanceof AiCrisisEvent)->values();
    }
}
