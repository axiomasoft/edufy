<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

final readonly class CrossBorderNotificationRetentionPolicy implements RetentionPolicy
{
    public function model(): string
    {
        return AiCrossBorderNotification::class;
    }

    public function mechanism(): string
    {
        return 'retain';
    }

    public function settingKey(): string
    {
        return '';
    }

    public function guards(): array
    {
        return [CrossBorderEvidenceRetentionPolicy::BASIS];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return (new CrossBorderEvidenceRetentionPolicy(modelClass: AiCrossBorderNotification::class))->purge(at: $at);
    }
}
