<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Illuminate\Database\Eloquent\Model;

interface RetentionHoldFacts
{
    public function register(RetentionHoldReader $reader): void;

    /**
     * @param  class-string<Model>  $modelClass
     * @return ?string skip reason; owner errors fail closed and never allow purge
     */
    public function skipReason(string $modelClass, string $rowId): ?string;
}
