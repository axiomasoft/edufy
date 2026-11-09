<?php

declare(strict_types=1);

namespace Platform\Presentation\Internal;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Platform\Infrastructure\Clients\Owners\HttpTenantPageReader;
use Platform\Infrastructure\Lifecycle\LocalLifecycleSchoolDirectory;

final readonly class TenantsHandlers
{
    public function __construct(private HttpTenantPageReader $owners) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $type = $request->payload['scope_type'];
        $owner = match ($type) {
            'school' => 'school',
            'ministry' => 'government',
            default => throw new WireException(ErrorCode::Invalid),
        };
        $grants = config('platform.wire.tenant_directory_machine_grants.'.$request->caller->service, []);
        if ($request->actorCredential !== null || $request->scope['type'] !== 'platform' || $request->scope['owner'] !== 'platform'
            || $request->scope['id'] !== null || $request->scope['purpose'] !== 'tenants.read' || ! is_array($grants) || ! in_array($type, $grants, true) || $request->caller->service === $owner) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $context = new CallContext(CallContext::uuid(), $request->correlationId,
            ['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => 'tenants.read'],
            causationId: $request->operationId);
        $page = $this->owners->read($owner, $request->payload['after_id'], $request->payload['limit'], $context);

        return new HandlerResult(['result' => [
            'tenants' => array_map(static fn (array $row): array => ['id' => $row['id'], 'state' => $row['is_active']], $page['tenants']),
            'next_after_id' => $page['next_after_id'],
        ]]);
    }

    public function acknowledgedSchools(OperationRequest $request, LocalLifecycleSchoolDirectory $directory): HandlerResult
    {
        // ACK access is independent of live tenant inventory, including for the school caller.
        $grants = config('platform.wire.lifecycle_school_directory_machine_grants.'.$request->caller->service, []);
        if ($request->actorCredential !== null || $request->scope['type'] !== 'platform' || $request->scope['owner'] !== 'platform'
            || $request->scope['id'] !== null || $request->scope['purpose'] !== 'lifecycle_school_directory.read'
            || ! is_array($grants) || ! in_array('school', $grants, true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        try {
            return new HandlerResult(['result' => $directory->readPage(
                $request->payload['acknowledgement_id'], $request->payload['offset'], $request->payload['limit'],
            )]);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        }
    }
}
