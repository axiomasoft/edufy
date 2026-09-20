<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;
use Platform\Infrastructure\Lifecycle\Concerns\PurgesRowsByRetentionDays;

abstract readonly class DerivedArtifactsRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(protected RetentionDays $retention) {}

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'ai.derived_artifacts_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return $this->purgeRows(
            modelClass: $this->model(),
            days: $this->retention->days(key: $this->settingKey()),
            at: $at,
        );
    }
}
