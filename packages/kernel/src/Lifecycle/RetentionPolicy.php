<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

interface RetentionPolicy
{
    /** @return class-string<Model> */
    public function model(): string;

    public function mechanism(): string;

    public function settingKey(): string;

    /** @return list<string> */
    public function guards(): array;

    public function purge(CarbonImmutable $at): RetentionResult;
}
