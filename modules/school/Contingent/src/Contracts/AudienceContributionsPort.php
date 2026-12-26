<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use Closure;
use Edufy\Wire\Server\OperationRequest;

/** Contract port allowing school modules to register audience selector resolvers. */
interface AudienceContributionsPort
{
    /** @param Closure(OperationRequest, ?string): list<string> $resolver Runs in the request tenant; receives the payload school (null = platform). */
    public function register(string $selector, Closure $resolver): void;

    /** @return Closure(OperationRequest, ?string): list<string>|null */
    public function for(string $selector): ?Closure;
}
