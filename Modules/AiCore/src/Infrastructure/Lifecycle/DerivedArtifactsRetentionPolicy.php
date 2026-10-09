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

    public function __construct(protected RetentionDays|false|null $retention = null) {}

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.lifecycle.derivedartifactsretentionpolicy.purge');
        return $this->purgeRows(
            modelClass: $this->model(),
            days: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \Platform\Contracts\RetentionDays::class)->days(key: $this->settingKey()),
            at: $at,
        );
    }
}
