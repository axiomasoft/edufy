<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Contracts\PretrainingGate;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class IsPretrainingSatisfied implements PretrainingGate
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function isSatisfied(string $studentId, string $topicId): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.ispretrainingsatisfied.isSatisfied');
        $scopeIds = [];
        if (! \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->isPlatform()) {
            $schoolId = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId();
            if ($schoolId === null) {
                throw new \LogicException('School context is required for pretraining settings.');
            }
            $scopeIds['school'] = $schoolId;
        }

        $enabled = (bool) \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Platform\Contracts\SettingsPort::class)->resolve(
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
