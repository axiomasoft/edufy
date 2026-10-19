<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use SchoolOrg\Application\Ports\Identity\SchoolPermissionReader;

/** Current school-owned permission facts. The caller still authenticates its actor before an effect. */
final readonly class SchoolPermissionHandlers
{
    public function __construct(private SchoolPermissionReader $permissions, private SchoolWireScope $scope) {}

    public function roleFor(OperationRequest $request): HandlerResult
    {
        $this->school($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->permissions->roleFor(
            actorId: $request->payload['actor_id'], permission: $request->payload['permission'],
        )]));
    }

    public function actorIdsFor(OperationRequest $request): HandlerResult
    {
        $this->school($request);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->permissions->actorIdsFor(
            permission: $request->payload['permission'],
        )]));
    }

    private function school(OperationRequest $request): void
    {
        if ($request->scope['owner'] !== 'school' || $request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden);
        }
    }
}
