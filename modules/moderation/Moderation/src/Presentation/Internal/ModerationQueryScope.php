<?php

declare(strict_types=1);

namespace Moderation\Presentation\Internal;

use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

final readonly class ModerationQueryScope
{
    public function __construct(private TenantContext $tenant) {}

    public function run(OperationRequest $request, callable $query): mixed
    {
        $scope = $request->scope;
        $key = match (true) {
            $scope['type'] === 'platform' && $scope['id'] === null => TenantKey::platform(),
            $scope['type'] === 'school' && is_string($scope['id']) && Str::isUuid($scope['id']) => new TenantKey('school', $scope['id']),
            default => throw new WireException(ErrorCode::Invalid, [['pointer' => '/scope', 'reason' => 'moderation.scope_is_school_or_platform']]),
        };

        try {
            return $this->tenant->runFor($key, $query);
        } catch (RetentionHoldLookupFailed|CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'moderation.dependency_unavailable']]);
        }
    }
}
