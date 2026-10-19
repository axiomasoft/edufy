<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\Concerns\PurgesRowsByRetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

final readonly class CrisisRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(private RetentionDays|false|null $retention = null) {}

    public function model(): string
    {
        return AiCrisisEvent::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'privacy.crisis_event_retention_years';
    }

    public function guards(): array
    {
        return ['effective_retention', 'crisis_retention_floor'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        OwnerAdmission::require('ai.infrastructure.lifecycle.crisisretentionpolicy.purge');
        $years = OwnerAdmission::resolve($this->retention, RetentionDays::class)->days(key: $this->settingKey());

        return $this->purgeRows(
            modelClass: AiCrisisEvent::class,
            days: $years * 365,
            at: $at,
            timestampColumn: 'detected_at',
        );
    }
}
