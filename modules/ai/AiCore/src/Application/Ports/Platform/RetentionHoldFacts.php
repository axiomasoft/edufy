<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Illuminate\Database\Eloquent\Model;

/** Local consumer copy of Platform/Contracts/RetentionHoldFacts (owner: platform); owner protocol integration pending. */
interface RetentionHoldFacts
{
    public function register(RetentionHoldReader $reader): void;

    /**
     * @param  class-string<Model>  $modelClass
     * @return ?string skip reason; owner errors fail closed and never allow purge
     */
    public function skipReason(string $modelClass, string $rowId): ?string;
}
