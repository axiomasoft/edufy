<?php

declare(strict_types=1);

namespace Platform\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Application\Lifecycle\LifecycleIdempotency;
use Platform\Application\Settings\SettingsResolver;
use Platform\Contracts\AuditReadFeed;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\ScopeLevelRegistry;
use Platform\Infrastructure\Settings\SettingsCatalog;

/** Owner handlers for the platform v1 contract. */
final readonly class PlatformHandlers
{
    public function __construct(
        private SettingsResolver $settings,
        private TenantContext $tenant,
        private SettingsCatalog $catalog,
        private ScopeLevelRegistry $levels,
        private AuditReadFeed $audit,
        private LifecycleCoordinator $lifecycle,
        private LifecycleIdempotency $idempotency,
        private LifecycleSchoolDirectory $schools,
    ) {}

    public function snapshot(OperationRequest $request, bool $withStrictKeys = false): HandlerResult
    {
        $type = $request->payload['scope_type'] ?? null;
        $id = $request->payload['scope_id'] ?? null;
        $keys = $request->payload['keys'] ?? null;
        if (! is_string($type) || ! is_array($keys) || ! in_array($type, TenantKey::TYPES, true)) {
            throw new WireException(ErrorCode::Invalid);
        }
        if ($type === 'platform') {
            if ($id !== null) {
                throw new WireException(ErrorCode::Invalid);
            }
            $key = TenantKey::platform();
            $scopeIds = [];
        } else {
            if (! is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
                throw new WireException(ErrorCode::Invalid);
            }
            $key = new TenantKey($type, $id);
            $level = $type === 'person' ? 'user' : $type;
            $scopeIds = [$level => $id];
        }
        $stringKeys = [];
        foreach ($keys as $setting) {
            if (! is_string($setting)) {
                throw new WireException(ErrorCode::Invalid);
            }
            $stringKeys[] = $setting;
        }
        $snapshot = $this->tenant->runFor($key, fn (): array => $this->settings->snapshot(keys: $stringKeys, scopeIds: $scopeIds));

        return new HandlerResult(['result' => [
            'version' => $snapshot['version'],
            'values' => (object) $snapshot['values'],
        ] + ($withStrictKeys ? ['strict_keys' => $snapshot['strict_keys'], 'missing' => $snapshot['missing'],
            'keyset_hash' => $snapshot['keyset_hash']] : [])]);
    }

    /** v2 includes strict keys (S5) and keyset coverage; v1 keeps its N-1 response shape. */
    public function snapshotV2(OperationRequest $request): HandlerResult
    {
        return $this->snapshot($request, withStrictKeys: true);
    }

    public function synchronize(OperationRequest $request): HandlerResult
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $this->catalog->synchronize();
        });

        return new HandlerResult([]);
    }

    public function activeLevels(OperationRequest $request): HandlerResult
    {
        $resolver = $request->payload['resolver'] ?? null;
        if (! is_string($resolver)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $result = [];
        foreach ($this->levels->activeLevelsFor($resolver) as $level) {
            $result[] = ['key' => $level->key, 'precedence' => $level->precedence, 'carrier_table' => $level->carrierTable];
        }

        return new HandlerResult(['result' => $result]);
    }

    public function auditForAction(OperationRequest $request): HandlerResult
    {
        $action = $request->payload['action'] ?? null;
        if (! is_string($action)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $result = [];
        foreach ($this->audit->forAction($action) as $row) {
            $result[] = ['action' => $row['record']->action, 'id' => $row['key']->id];
        }

        return new HandlerResult(['result' => $result]);
    }

    public function submit(OperationRequest $request): HandlerResult
    {
        $stored = $this->recall(request: $request);
        if ($stored !== null) {
            return new HandlerResult(['result' => $stored], 'pending');
        }
        $type = $request->payload['request_type'] ?? null;
        $subject = $request->payload['subject_id'] ?? null;
        if (! is_string($type) || ! is_string($subject)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $key = $this->tenantKey(scope: $request->scope);
        $created = $this->tenant->runFor($key, fn () => $this->lifecycle->submit(
            subjectUserId: $subject,
            requestedBy: $subject,
            purpose: $type,
            scope: $request->scope,
            schoolId: $key->storedId(),
        ));
        $result = ['request_id' => $created->id];
        $this->remember(request: $request, result: $result);

        return new HandlerResult(['result' => $result], 'pending');
    }

    public function status(OperationRequest $request): HandlerResult
    {
        $id = $request->payload['request_id'] ?? null;
        if (! is_string($id)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $key = $this->tenantKey(scope: $request->scope);
        $result = $this->tenant->runFor($key, fn (): array => $this->lifecycle->status(requestId: $id));

        return new HandlerResult(['result' => $result]);
    }

    public function ack(OperationRequest $request): HandlerResult
    {
        $stored = $this->recall(request: $request);
        if ($stored !== null) {
            return new HandlerResult(['result' => $stored]);
        }
        $owner = $request->payload['owner'] ?? null;
        $commandId = $request->payload['command_id'] ?? null;
        $version = $request->payload['version'] ?? null;
        $disposition = $request->payload['disposition'] ?? null;
        if (! is_string($owner) || ! is_string($commandId) || ! is_int($version) || ! is_string($disposition)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $entryIds = [];
        foreach ($request->payload['school_ids'] ?? [] as $entryId) {
            if (! is_string($entryId)) {
                throw new WireException(ErrorCode::Invalid);
            }
            $entryIds[] = $entryId;
        }
        $deletedAt = $request->payload['deleted_at'] ?? null;
        if ($deletedAt !== null && ! is_string($deletedAt)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $key = $this->tenantKey(scope: $request->scope);
        $result = $this->tenant->runFor($key, fn (): array => $this->lifecycle->acknowledge(
            owner: $owner,
            commandId: $commandId,
            version: $version,
            disposition: $disposition,
            deletedAt: $deletedAt,
            entryIds: $entryIds,
        ));
        $this->remember(request: $request, result: $result);

        return new HandlerResult(['result' => $result]);
    }

    public function schoolIds(OperationRequest $request): HandlerResult
    {
        try {
            $ids = [];
            foreach ($this->schools->schoolIds() as $id) {
                $ids[] = $id;
            }
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return new HandlerResult(['result' => $ids]);
    }

    /** @param array{type: string, owner: string, id: ?string, purpose: string} $scope */
    private function tenantKey(array $scope): TenantKey
    {
        if ($scope['type'] === 'platform') {
            return TenantKey::platform();
        }
        if (! is_string($scope['id'] ?? null)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return new TenantKey($scope['type'], $scope['id']);
    }

    /** @return array<string, mixed>|null */
    private function recall(OperationRequest $request): ?array
    {
        return $this->idempotency->recall(
            caller: $request->caller->service,
            operationId: $request->operationId,
            hash: $this->idempotency->hash(operation: $request->operation->id, scope: $request->scope, payload: $request->payload, expectedRevision: $request->expectedRevision),
        );
    }

    /** @param array<string, mixed> $result */
    private function remember(OperationRequest $request, array $result): void
    {
        $this->idempotency->store(
            caller: $request->caller->service,
            operationId: $request->operationId,
            hash: $this->idempotency->hash(operation: $request->operation->id, scope: $request->scope, payload: $request->payload, expectedRevision: $request->expectedRevision),
            response: $result,
        );
    }
}
