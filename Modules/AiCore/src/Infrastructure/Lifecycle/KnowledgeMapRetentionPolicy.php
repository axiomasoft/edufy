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

    public function __construct(private RetentionDays|false|null $retention = null) {}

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.lifecycle.knowledgemapretentionpolicy.purge');
        return $this->purgeRows(
            modelClass: KnowledgeMapEntry::class,
            days: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \Platform\Contracts\RetentionDays::class)->days(key: $this->settingKey()),
            at: $at,
            timestampColumn: 'updated_at',
        );
    }
}
