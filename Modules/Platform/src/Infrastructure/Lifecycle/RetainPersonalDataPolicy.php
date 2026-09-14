<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\RetentionResult;

final readonly class RetainPersonalDataPolicy implements RetentionPolicy
{
    /** @param class-string $modelClass */
    public function __construct(private string $modelClass, private string $basis) {}

    public function model(): string
    {
        return $this->modelClass;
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
        return [$this->basis];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        return new RetentionResult;
    }
}
