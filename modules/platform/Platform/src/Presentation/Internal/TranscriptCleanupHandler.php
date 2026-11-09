<?php

declare(strict_types=1);

namespace Platform\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Platform\Application\Lifecycle\TranscriptCleanupGrants;

final readonly class TranscriptCleanupHandler
{
    public function __construct(private TenantContext $tenant, private TranscriptCleanupGrants $grants) {}

    public function current(OperationRequest $request): HandlerResult
    {
        $scope = $request->scope;

        if ($request->caller->service !== 'community' || $request->actorCredential !== null
            || $scope['owner'] !== 'platform' || $scope['type'] !== 'school'
            || $scope['purpose'] !== 'transcript_cleanup.authorize' || ! is_string($scope['id']) || ! Str::isUuid($scope['id'])) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $id = $request->payload['grant_id'] ?? null;
        $token = $request->payload['token'] ?? null;
        $hash = $request->payload['job_hash'] ?? null;

        if (! is_string($id) || ! is_string($token) || ! is_string($hash)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->tenant->runFor(new TenantKey('school', $scope['id']), fn (): HandlerResult => new HandlerResult([
            'result' => $this->grants->current($id, $token, $hash),
        ]));
    }
}
