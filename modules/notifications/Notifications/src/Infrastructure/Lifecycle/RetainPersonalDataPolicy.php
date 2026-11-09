<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Database\Eloquent\Model;

final readonly class RetainPersonalDataPolicy implements RetentionPolicy
{
    /** @param class-string<Model> $modelClass */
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
