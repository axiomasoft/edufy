<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Application\Entitlements\CheckAgentEntitlement;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

/** C4.1: commerce.entitlements.check — school scope; the scope school must be the asked school. */
final readonly class EntitlementHandlers
{
    public function __construct(private TenantContext $tenant, private CheckAgentEntitlement $check) {}

    public function check(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        if ($request->scope['type'] !== 'school' || $request->scope['id'] !== $schoolId) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'commerce.school_scope_mismatch']]);
        }
        $enabled = $this->tenant->runFor(TenantKey::platform(), fn (): ?bool => $this->check->check($schoolId, (string) $request->payload['agent_code']));
        if ($enabled === null) {
            throw new WireException(ErrorCode::NotFound, [['pointer' => '/payload/agent_code', 'reason' => 'commerce.entitlement_not_set']]);
        }

        return new HandlerResult(['result' => $enabled]);
    }
}
