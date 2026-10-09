<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\Concerns\PurgesRowsByRetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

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
        OwnerAdmission::require('ai.infrastructure.lifecycle.knowledgemapretentionpolicy.purge');

        return $this->purgeRows(
            modelClass: KnowledgeMapEntry::class,
            days: OwnerAdmission::resolve($this->retention, RetentionDays::class)->days(key: $this->settingKey()),
            at: $at,
            timestampColumn: 'updated_at',
        );
    }
}
