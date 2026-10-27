<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

final readonly class RunScope
{
    public static function key(OperationRequest $request): TenantKey
    {
        $scope = $request->scope;
        if (($scope['owner'] ?? null) !== 'ai' || ($scope['purpose'] ?? null) !== substr($request->operation->id, 3)
            || ! in_array($scope['type'] ?? null, ['school', 'platform'], true)
            || (($scope['type'] === 'platform') !== ($scope['id'] === null))) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new TenantKey($scope['type'], $scope['id']);
    }
}
