<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Models\KnowledgeMapEntry;
use Carbon\CarbonImmutable;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;
use Platform\Infrastructure\Lifecycle\Concerns\PurgesRowsByRetentionDays;

final readonly class KnowledgeMapRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(private RetentionDays $retention) {}

    public function model(): string
    {
        return KnowledgeMapEntry::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'ai.knowledge_map_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return $this->purgeRows(
            modelClass: KnowledgeMapEntry::class,
            days: $this->retention->days(key: $this->settingKey()),
            at: $at,
            timestampColumn: 'updated_at',
        );
    }
}
