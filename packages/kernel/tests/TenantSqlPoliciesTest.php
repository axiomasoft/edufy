<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tests;

use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use LogicException;
use PHPUnit\Framework\TestCase;

/** Review A F1 / owner decision R1: owner-registered tenant SQL policies the generic runtime guard reads. */
final class TenantSqlPoliciesTest extends TestCase
{
    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_provider_binds_carrier_policies_and_ancestry_leases_as_singletons(): void
    {
        $app = new Application(sys_get_temp_dir());
        (new KernelServiceProvider($app))->register();

        self::assertSame($app->make(TenantSqlCarrierPolicies::class), $app->make(TenantSqlCarrierPolicies::class));
        self::assertSame($app->make(ScopeAncestryLeases::class), $app->make(ScopeAncestryLeases::class));
    }

    public function test_empty_policies_add_nothing(): void
    {
        $policies = new TenantSqlCarrierPolicies(KernelServiceProvider::allowsClass());

        self::assertNull($policies->ruleFor('any_table'));
        self::assertFalse($policies->allowsNullableSchoolScope('any_table'));
        self::assertSame(['rules' => [], 'nullable_school_scope' => []], $policies->snapshot());
    }

    public function test_rules_and_nullable_tables_are_unique_per_table(): void
    {
        $policies = new TenantSqlCarrierPolicies(KernelServiceProvider::allowsClass());
        $rule = new FixtureCarrierRule(['fx_carriers', 'fx_children']);
        $policies->rule($rule);
        $policies->nullableSchoolScope(self::class, 'fx_shared');

        self::assertSame($rule, $policies->ruleFor('fx_children'));
        self::assertTrue($policies->allowsNullableSchoolScope('fx_shared'));
        self::assertFalse($policies->allowsNullableSchoolScope('fx_carriers'));
        self::assertSame(['rules' => ['fx_carriers' => FixtureCarrierRule::class, 'fx_children' => FixtureCarrierRule::class],
            'nullable_school_scope' => ['fx_shared' => self::class]], $policies->snapshot());

        $this->expectException(LogicException::class);
        $policies->rule(new FixtureCarrierRule(['fx_children']));
    }

    public function test_nullable_scope_is_refused_twice_or_without_an_owner(): void
    {
        $policies = new TenantSqlCarrierPolicies(KernelServiceProvider::allowsClass());
        $policies->nullableSchoolScope(self::class, 'fx_shared');
        foreach ([fn () => $policies->nullableSchoolScope(self::class, 'fx_shared'), fn () => $policies->nullableSchoolScope('Foreign\\Missing', 'fx_other'),
            fn () => $policies->nullableSchoolScope(self::class, 'Bad-Name'), fn () => (new TenantSqlCarrierPolicies)->rule(new FixtureCarrierRule(['fx']))] as $call) {
            try {
                $call();
                self::fail('registration was accepted');
            } catch (LogicException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_ancestry_leases_need_an_owner_columns_and_a_unique_table(): void
    {
        $leases = new ScopeAncestryLeases(KernelServiceProvider::allowsClass());
        $leases->register(self::class, 'fx_scopes', 'school', ['region_id', 'network_id']);

        self::assertSame(['fx_scopes' => ['level' => 'school', 'columns' => ['region_id', 'network_id'], 'owner' => self::class]], $leases->tables());
        foreach ([fn () => $leases->register(self::class, 'fx_scopes', 'school', ['region_id']), fn () => $leases->register(self::class, 'fx_other', 'school', []),
            fn () => $leases->register('Foreign\\Missing', 'fx_third', 'school', ['region_id']), fn () => (new ScopeAncestryLeases)->register(self::class, 'fx', 'school', ['a_id'])] as $call) {
            try {
                $call();
                self::fail('lease registration was accepted');
            } catch (LogicException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_owner_frame_exemption_grants_only_select_from_named_prefixes(): void
    {
        $exemption = new class extends OwnerFrameSqlExemption
        {
            protected function selectFramePrefixes(): array
            {
                return ['Fixture\\Detectors\\', 'Fixture\\Holds\\Reader'];
            }
        };

        self::assertTrue($exemption->bypassesSelect('t', [['class' => 'Fixture\\Detectors\\Orphans', 'function' => 'detect']]));
        self::assertTrue($exemption->bypassesSelect('t', [['function' => 'closure'], ['class' => 'Fixture\\Holds\\Reader', 'function' => 'holds']]));
        self::assertTrue($exemption->bypassesSelect('t', [['class' => 'Fixture\\Holds\\Reader@anonymous\\0', 'function' => 'holds']]));
        self::assertFalse($exemption->bypassesSelect('t', [['class' => 'Fixture\\Holds\\ReaderExtra', 'function' => 'holds']]));
        self::assertFalse($exemption->bypassesSelect('t', [['class' => 'Fixture\\Other\\Detectors\\Orphans', 'function' => 'detect']]));
        self::assertFalse($exemption->bypassesStatement('select 1'));
        self::assertFalse($exemption->bypassesPlatformRead('select 1', [['class' => 'Fixture\\Detectors\\Orphans', 'function' => 'detect']]));
    }
}

final readonly class FixtureCarrierRule implements TenantSqlCarrierRule
{
    /** @param list<string> $tables */
    public function __construct(private array $tables) {}

    public function tables(): array
    {
        return $this->tables;
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        return false;
    }
}
