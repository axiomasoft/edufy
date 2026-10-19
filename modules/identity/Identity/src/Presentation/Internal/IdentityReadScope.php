<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

final readonly class IdentityReadScope
{
    public function __construct(private TenantContext $tenant) {}

    public function run(OperationRequest $request, Closure $read, bool $schoolOnly = false): HandlerResult
    {
        $scope = $request->scope;
        if ($scope['owner'] !== 'identity' || ! in_array($scope['type'], $schoolOnly ? ['school'] : ['school', 'platform'], true)
            || ($scope['type'] === 'school' && ! Str::isUuid($scope['id'] ?? '')) || ($scope['type'] === 'platform' && $scope['id'] !== null)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new HandlerResult(['result' => $this->tenant->runFor(new TenantKey($scope['type'], $scope['id']), $read)]);
    }

    public function actor(OperationRequest $request): string
    {
        $actor = $request->payload['actor_id'];
        if (! Str::isUuid($actor)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $actor;
    }
}
