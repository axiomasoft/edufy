<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Carbon\CarbonImmutable;

interface RetentionPolicy
{
    /** @return class-string */
    public function model(): string;

    public function mechanism(): string;

    public function settingKey(): string;

    /** @return list<string> */
    public function guards(): array;

    public function purge(CarbonImmutable $at): RetentionResult;
}
