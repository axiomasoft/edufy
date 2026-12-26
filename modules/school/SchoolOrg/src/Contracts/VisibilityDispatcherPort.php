<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use Closure;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;

/** Contract port allowing school modules to register object-type visibility resolvers. */
interface VisibilityDispatcherPort
{
    /** @param Closure(OperationRequest): HandlerResult $resolver */
    public function register(string $objectType, Closure $resolver): void;

    public function check(OperationRequest $request): HandlerResult;
}
