<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\Concerns\PurgesRowsByRetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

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
        OwnerAdmission::require('ai.infrastructure.lifecycle.derivedartifactsretentionpolicy.purge');

        return $this->purgeRows(
            modelClass: $this->model(),
            days: OwnerAdmission::resolve($this->retention, RetentionDays::class)->days(key: $this->settingKey()),
            at: $at,
        );
    }
}
