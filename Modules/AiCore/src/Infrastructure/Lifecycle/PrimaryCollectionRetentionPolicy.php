<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Models\AiPrimaryCollection;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

/** Числовой срок хранения первичного сбора назначает P14.8. До него запись удерживается и удаляется только стиранием субъекта. */
final readonly class PrimaryCollectionRetentionPolicy implements RetentionPolicy
{
    public function model(): string
    {
        return AiPrimaryCollection::class;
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
        return ['primary_collection_until_named_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return new RetentionResult;
    }
}
