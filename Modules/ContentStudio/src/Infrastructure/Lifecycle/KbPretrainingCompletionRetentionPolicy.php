<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;
use Platform\Infrastructure\Lifecycle\Concerns\PurgesRowsByRetentionDays;

final readonly class KbPretrainingCompletionRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(private RetentionDays|false|null $retention = null) {}

    public function model(): string
    {
        return KbPretrainingCompletion::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'privacy.kb_pretraining_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.lifecycle.kbpretrainingcompletionretentionpolicy.purge');
        return $this->purgeRows(
            modelClass: KbPretrainingCompletion::class,
            days: \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \Platform\Contracts\RetentionDays::class)->days(key: $this->settingKey()),
            at: $at,
            timestampColumn: 'completed_at',
        );
    }
}
