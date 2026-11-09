<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Contracts\PretrainingGate;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class IsPretrainingSatisfied implements PretrainingGate
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function isSatisfied(string $studentId, string $topicId): bool
    {
        OwnerAdmission::require('content.application.knowledge.ispretrainingsatisfied.isSatisfied');
        $scopeIds = [];
        if (! OwnerAdmission::resolve($this->tenant, TenantContext::class)->isPlatform()) {
            $schoolId = OwnerAdmission::resolve($this->tenant, TenantContext::class)->key()->storedId();
            if ($schoolId === null) {
                throw new \LogicException('School context is required for pretraining settings.');
            }
            $scopeIds['school'] = $schoolId;
        }

        $enabled = (bool) OwnerAdmission::resolve($this->settings, SettingsPort::class)->resolve(
            key: 'kb.pretraining_gate_enabled',
            scopeIds: $scopeIds,
        );

        if (! $enabled) {
            return true;
        }

        return KbPretrainingCompletion::query()
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->exists();
    }
}
