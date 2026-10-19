<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Identity\Contracts\SchoolPermissionReader;

/** Role facts only; service authentication does not authenticate an end user or authorize an effect. */
final readonly class SchoolPermissionHandlers
{
    public function __construct(private SchoolPermissionReader $permissions, private IdentityReadScope $scope) {}

    public function roleFor(OperationRequest $request): HandlerResult
    {
        return $this->scope->run($request, fn (): ?string => $this->permissions->roleFor($this->scope->actor($request), $request->payload['permission']), true);
    }

    public function actorIdsFor(OperationRequest $request): HandlerResult
    {
        return $this->scope->run($request, fn (): array => $this->permissions->actorIdsFor($request->payload['permission']), true);
    }
}
