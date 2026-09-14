<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Illuminate\Database\Eloquent\Model;

interface DataLifecycleRegistry
{
    /** @param class-string<Model> $model
     * @param class-string<RetentionPolicy> $policy */
    public function register(string $model, string $policy): void;

    /** @param class-string<Model> $model */
    public function policyFor(string $model): RetentionPolicy;

    /** @return array<class-string, RetentionPolicy> */
    public function policies(): array;
}
