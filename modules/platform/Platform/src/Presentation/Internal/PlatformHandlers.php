<?php

declare(strict_types=1);

namespace Platform\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Platform\Application\Settings\SettingsResolver;
use Platform\Contracts\AuditReadFeed;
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
    ) {}

    public function snapshot(OperationRequest $request): HandlerResult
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
        $values = $snapshot['values'];

        return new HandlerResult(['result' => [
            'version' => $snapshot['version'],
            'values' => $values === [] ? new \stdClass : $values,
        ]]);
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
}
