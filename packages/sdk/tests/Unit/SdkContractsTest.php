<?php

declare(strict_types=1);

namespace Edufy\Sdk\Tests\Unit;

use Edufy\Sdk\Attributes\ExposeMcp;
use Edufy\Sdk\Attributes\ExposeWire;
use Edufy\Sdk\Attributes\HitlPolicy;
use Edufy\Sdk\Attributes\IdempotencyPolicy;
use Edufy\Sdk\Attributes\Operation;
use Edufy\Sdk\Attributes\RequiresEntitlement;
use Edufy\Sdk\Operations\OperationContext;
use Edufy\Sdk\Settings\CascadeEvaluator;
use Edufy\Sdk\Settings\SettingDefinition;
use Edufy\Sdk\Settings\SettingOverrideLayer;
use Edufy\Sdk\Settings\SettingsScopeLevel;
use Edufy\Sdk\ValueObjects\MoneyString;
use Edufy\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SdkContractsTest extends TestCase
{
    public function test_mutation_requires_idempotency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Operation(id: 'billing.invoice.create', mutation: true, idempotency: IdempotencyPolicy::NONE);
    }

    public function test_read_rejects_confirmation_gate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Operation(id: 'billing.invoice.read', mutation: false, hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE);
    }

    public function test_expose_wire_validates_caller_and_budget(): void
    {
        $wire = new ExposeWire('/internal/v1/school/facts', ['government', 'platform']);
        self::assertSame('/internal/v1/school/facts', $wire->path);

        $this->expectException(InvalidArgumentException::class);
        new ExposeWire('/internal/v1/school/facts', ['INVALID SERVICE!']);
    }

    public function test_operation_context_enforces_deadline_and_channel(): void
    {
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
            channel: 'wire',
            callerService: 'platform',
        );

        self::assertTrue($ctx->hasLicensedSlot('plan:pro'));
        self::assertTrue($ctx->hasPermission('docs.write'));
        self::assertSame(2000, $ctx->remainingBudgetMs(3_000_000_000));
        self::assertFalse($ctx->isExpired(4_999_999_999));
        self::assertTrue($ctx->isExpired(5_000_000_000));
    }

    public function test_cascade_evaluator_honors_parent_lock_and_max_level(): void
    {
        $def = new SettingDefinition('ui.theme', 'string', 'light', SettingsScopeLevel::Organization);
        $resolved = CascadeEvaluator::evaluate($def, [
            new SettingOverrideLayer(SettingsScopeLevel::User, 'neon'),
            new SettingOverrideLayer(SettingsScopeLevel::Region, 'dark', lockedByParent: true),
            new SettingOverrideLayer(SettingsScopeLevel::Organization, 'solarized'),
        ]);
        self::assertSame('dark', $resolved);
    }

    public function test_value_objects_and_attributes(): void
    {
        $uuid = new UuidV7('01950000-0000-7000-8000-000000000001');
        self::assertSame('01950000-0000-7000-8000-000000000001', (string) $uuid);

        $money = new MoneyString('125.50', 'RUB');
        self::assertSame('125.50 RUB', (string) $money);

        $slot = new RequiresEntitlement('app:crm');
        self::assertSame('app:crm', $slot->slot);

        $mcp = new ExposeMcp('docs.read_item', 'Reads one document');
        self::assertSame('read_only', $mcp->riskMode);
    }
}
