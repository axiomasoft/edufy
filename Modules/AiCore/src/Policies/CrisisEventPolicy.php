<?php

declare(strict_types=1);

namespace AiCore\Policies;

use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Models\AiCrisisEvent;
use Identity\Contracts\CrisisStakeholderReader;
use Identity\Contracts\SchoolMembershipReader;
use InvalidArgumentException;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CrisisEventPolicy
{
    public function __construct(
        private TenantContext $tenant,
        private SchoolMembershipReader $memberships,
        private CrisisStakeholderReader $stakeholders,
        private SettingsPort $settings,
    ) {}

    public function view(string $actorId, AiCrisisEvent $event): bool
    {
        return $this->canAccess(actorId: $actorId, event: $event);
    }

    public function review(string $actorId, AiCrisisEvent $event): bool
    {
        return $this->canAccess(actorId: $actorId, event: $event);
    }

    public function supportsSourceType(?string $sourceType): bool
    {
        if ($sourceType === null) {
            return true;
        }

        return in_array($sourceType, [
            CrisisSourceType::Synthetic->value,
            ...CrisisSourceType::factualPrescreenValues(),
            CrisisSourceType::ModReport->value,
            CrisisSourceType::AiSession->value,
        ], true);
    }

    private function canAccess(string $actorId, AiCrisisEvent $event): bool
    {
        $schoolId = $this->tenant->schoolId();
        if ($schoolId === null || ! $this->supportsSourceType(sourceType: $event->source_type)) {
            return false;
        }

        $studentFacts = $this->memberships->inSchool(userId: (string) $event->student_id, schoolId: $schoolId);
        if (! $studentFacts->student) {
            return false;
        }

        $actorFacts = $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId);
        if (in_array('director', $actorFacts->positions, true) || in_array('admin', $actorFacts->positions, true)) {
            return true;
        }

        $roles = $this->settings->resolve(key: 'ntf.crisis_recipient_roles');
        if (! is_array($roles) || $roles === []) {
            throw new InvalidArgumentException('ntf.crisis_recipient_roles должен содержать непустой список ролей.');
        }

        return in_array(
            $actorId,
            $this->stakeholders->recipientUserIds(
                studentId: (string) $event->student_id,
                roles: ModelSnapshot::stringList(array_values($roles)),
            ),
            true,
        );
    }
}
