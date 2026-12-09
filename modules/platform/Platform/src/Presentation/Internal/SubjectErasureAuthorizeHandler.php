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
use Platform\Application\Lifecycle\SubjectErasureAuthorizer;

final readonly class SubjectErasureAuthorizeHandler
{
    public function __construct(private TenantContext $tenant, private SubjectErasureAuthorizer $authorizer) {}

    public function authorize(OperationRequest $request): HandlerResult
    {
        $scope = $request->scope;
        if ($request->caller->service !== 'community' || $request->actorCredential !== null
            || $scope['owner'] !== 'platform' || $scope['type'] !== 'platform' || $scope['id'] !== null
            || $scope['purpose'] !== 'subject_erasure.authorize') {
            throw new WireException(ErrorCode::Forbidden);
        }

        $requestId = $request->payload['request_id'] ?? null;
        $subject = $request->payload['subject_user_id'] ?? null;
        $kind = $request->payload['scope'] ?? null;
        if (! is_string($requestId) || ! Str::isUuid($requestId) || ! is_string($subject) || ! Str::isUuid($subject)
            || ! in_array($kind, SubjectErasureAuthorizer::SCOPES, true)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->tenant->runFor(TenantKey::platform(), fn (): HandlerResult => new HandlerResult([
            'result' => $this->authorizer->authorize($requestId, $subject, $kind),
        ]));
    }
}
