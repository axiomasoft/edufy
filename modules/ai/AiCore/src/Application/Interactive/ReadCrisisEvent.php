<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Policies\CrisisEventPolicy;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Collection;
use LogicException;

final readonly class ReadCrisisEvent
{
    public function __construct(
        private CrisisAuditReader $audit,
        private CrisisEventPolicy $policy,
        private TenantContext $tenant,
    ) {}

    public function readEvent(
        string $actorId,
        string $actorRole,
        string $schoolId,
        string $eventId,
        ?string $basis = null,
    ): ?AiCrisisEvent {
        $this->requireSchool($schoolId);
        $event = $this->audit->find(eventId: $eventId, metadataOnly: true);
        if ($event === null || ! $this->policy->view(actorId: $actorId, event: $event)) {
            return null;
        }

        $event = $this->audit->readEvent(
            actorId: $actorId,
            actorRole: $actorRole,
            schoolId: $schoolId,
            eventId: $eventId,
            read: fn (): ?AiCrisisEvent => $this->audit->find(eventId: $eventId),
            sourceType: $event->source_type,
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
        $this->requireSchool($schoolId);
        $event = $this->audit->find(eventId: $eventId, metadataOnly: true);
        if ($event === null || ! $this->policy->view(actorId: $actorId, event: $event)) {
            return null;
        }

        $fragment = $this->audit->readFragment(
            actorId: $actorId,
            actorRole: $actorRole,
            schoolId: $schoolId,
            eventId: $eventId,
            read: fn (): ?string => $this->audit->find(eventId: $eventId)?->transcript_fragment,
            basis: $basis,
            sourceType: $event->source_type,
        );

        return is_string($fragment) ? $fragment : null;
    }

    /** @return Collection<int, AiCrisisEvent> */
    public function readReviewQueue(string $actorId, string $actorRole, string $schoolId, int $limit = 100): Collection
    {
        ServiceCatalog::requireCapability('ai.application.interactive.readcrisisevent.readReviewQueue');
        $this->requireSchool($schoolId);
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

    private function requireSchool(string $schoolId): void
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school' || $scope->storedId() !== $schoolId) {
            throw new LogicException('Crisis reads require the current school context.');
        }
    }
}
