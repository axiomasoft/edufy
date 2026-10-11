<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use LogicException;

/**
 * C1.1: shared scope handling of every school wire handler. A school scope runs in that tenant, a platform scope in
 * the platform context; a payload school must equal the scope school (no cross-tenant call).
 */
final readonly class SchoolWireScope
{
    public function __construct(private TenantContext $tenant) {}

    /** @param callable(): HandlerResult $operation */
    public function run(OperationRequest $request, callable $operation): HandlerResult
    {
        try {
            return $this->tenant->runFor($this->key($request), $operation);
        } catch (WireException $e) {
            throw $e;
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'school.dependency_unavailable']]);
        } catch (LogicException $e) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'school.rejected']]);
        }
    }

    public function assertSchool(OperationRequest $request, mixed $schoolId): void
    {
        $scopeSchool = $request->scope['type'] === 'school' ? $request->scope['id'] : null;
        if ($schoolId !== $scopeSchool) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.tenant_mismatch']]);
        }
    }

    public function assertPlatform(OperationRequest $request): void
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.platform_scope_required']]);
        }
    }

    private function key(OperationRequest $request): TenantKey
    {
        if ($request->scope['type'] === 'school') {
            $id = $request->scope['id'];
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/scope/id', 'reason' => 'school.school_scope_requires_uuid']]);
            }

            return new TenantKey('school', $id);
        }
        if ($request->scope['type'] !== 'platform' || $request->scope['id'] !== null) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/scope/type', 'reason' => 'school.scope_is_school_or_platform']]);
        }

        return TenantKey::platform();
    }
}
