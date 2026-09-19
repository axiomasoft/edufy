<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Contracts\PretrainingGate;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

final readonly class IsPretrainingSatisfied implements PretrainingGate
{
    public function __construct(
        private SettingsPort $settings,
        private TenantContext $tenant,
    ) {}

    public function isSatisfied(string $studentId, string $topicId): bool
    {
        $scopeIds = $this->tenant->isPlatform()
            ? []
            : ['school' => $this->tenant->schoolId()];

        $enabled = (bool) $this->settings->resolve(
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
