<?php

declare(strict_types=1);

use Edufy\Sdk\Attributes\ExposeMcp;
use Edufy\Sdk\Attributes\ExposeWire;
use Edufy\Sdk\Attributes\HitlPolicy;
use Edufy\Sdk\Attributes\IdempotencyPolicy;
use Edufy\Sdk\Attributes\McpRiskMode;
use Edufy\Sdk\Attributes\Operation;
use Edufy\Sdk\Attributes\RequiresEntitlement;
use Edufy\Sdk\Operations\OperationChannel;
use Edufy\Sdk\Operations\OperationContext;
use Edufy\Sdk\Settings\CascadeEvaluator;
use Edufy\Sdk\Settings\SettingDefinition;
use Edufy\Sdk\Settings\SettingOverrideLayer;
use Edufy\Sdk\Settings\SettingsScopeLevel;
use Edufy\Sdk\ValueObjects\MoneyString;
use Edufy\Sdk\ValueObjects\UuidV7;

describe('Edufy SDK contracts', function (): void {
    it('requires idempotency for mutations', function (): void {
        expect(fn () => new Operation(id: 'billing.invoice.create', mutation: true, idempotency: IdempotencyPolicy::NONE))
            ->toThrow(InvalidArgumentException::class);
    });

    it('rejects confirmation gate on read operations', function (): void {
        expect(fn () => new Operation(id: 'billing.invoice.read', mutation: false, hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE))
            ->toThrow(InvalidArgumentException::class);
    });

    it('validates ExposeWire callers and paths', function (): void {
        $wire = new ExposeWire('/internal/v1/school/facts', ['government', 'platform']);
        expect($wire->path)->toBe('/internal/v1/school/facts');

        expect(fn () => new ExposeWire('/internal/v1/school/facts', ['INVALID SERVICE!']))
            ->toThrow(InvalidArgumentException::class);
    });

    it('enforces OperationContext deadlines and typed OperationChannel', function (): void {
        $ctx = new OperationContext(
            scopeType: 'organization',
            scopeId: '01950000-0000-7000-8000-000000000001',
            actorId: '01950000-0000-7000-8000-000000000002',
            activeRoleSlug: 'admin',
            licensedSlots: ['app:core', 'plan:pro'],
            permissions: ['docs.read', 'docs.write'],
            policyEpoch: 3,
            operationId: 'op-123',
            idempotencyKey: 'idem-123',
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: OperationChannel::Wire,
            callerService: 'platform',
        );

        expect($ctx->channel)->toBe(OperationChannel::Wire)
            ->and($ctx->hasLicensedSlot('plan:pro'))->toBeTrue()
            ->and($ctx->hasPermission('docs.write'))->toBeTrue()
            ->and($ctx->remainingBudgetMs(3_000_000_000))->toBe(2000)
            ->and($ctx->isExpired(4_999_999_999))->toBeFalse()
            ->and($ctx->isExpired(5_000_000_000))->toBeTrue();
    });

    it('honors parent lock and max level in CascadeEvaluator', function (): void {
        $def = new SettingDefinition('ui.theme', 'string', 'light', SettingsScopeLevel::Organization);
        $resolved = CascadeEvaluator::evaluate($def, [
            new SettingOverrideLayer(SettingsScopeLevel::User, 'neon'),
            new SettingOverrideLayer(SettingsScopeLevel::Region, 'dark', lockedByParent: true),
            new SettingOverrideLayer(SettingsScopeLevel::Organization, 'solarized'),
        ]);
        expect($resolved)->toBe('dark');
    });

    it('validates value objects and typed ExposeMcp risk mode', function (): void {
        expect((string) new UuidV7('01950000-0000-7000-8000-000000000001'))->toBe('01950000-0000-7000-8000-000000000001')
            ->and((string) new MoneyString('125.50', 'RUB'))->toBe('125.50 RUB')
            ->and((new RequiresEntitlement('app:crm'))->slot)->toBe('app:crm')
            ->and((new ExposeMcp('docs.read_item', 'Reads one document'))->riskMode)->toBe(McpRiskMode::ReadOnly);
    });
});
