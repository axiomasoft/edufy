<?php

declare(strict_types=1);

namespace AiCore\Policies;

use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Application\Ports\Identity\CrisisStakeholderReader;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use InvalidArgumentException;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class CrisisEventPolicy
{
    public function __construct(
        private TenantContext $tenant,
        private SchoolMembershipReader|false|null $memberships = null,
        private CrisisStakeholderReader|false|null $stakeholders = null,
        private SettingsPort|false|null $settings = null,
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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.policies.crisiseventpolicy.canAccess');
        $schoolId = $this->tenant->schoolId();
        if ($schoolId === null || ! $this->supportsSourceType(sourceType: $event->source_type)) {
            return false;
        }

        $studentFacts = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->memberships, \AiCore\Application\Ports\Identity\SchoolMembershipReader::class)->inSchool(userId: (string) $event->student_id, schoolId: $schoolId);
        if (! $studentFacts->student) {
            return false;
        }

        $actorFacts = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->memberships, \AiCore\Application\Ports\Identity\SchoolMembershipReader::class)->inSchool(userId: $actorId, schoolId: $schoolId);
        if (in_array('director', $actorFacts->positions, true) || in_array('admin', $actorFacts->positions, true)) {
            return true;
        }

        $roles = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'ntf.crisis_recipient_roles');
        if (! is_array($roles) || $roles === []) {
            throw new InvalidArgumentException('ntf.crisis_recipient_roles должен содержать непустой список ролей.');
        }

        return in_array(
            $actorId,
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->stakeholders, \AiCore\Application\Ports\Identity\CrisisStakeholderReader::class)->recipientUserIds(
                studentId: (string) $event->student_id,
                roles: ModelSnapshot::stringList(array_values($roles)),
            ),
            true,
        );
    }
}
