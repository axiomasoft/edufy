<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tests;

use Edufy\Kernel\Database\MigrationDownGuard;
use Edufy\Kernel\Database\MigrationDownGuardConfig;
use Edufy\Kernel\Database\RlsPolicyBuilder;
use Edufy\Kernel\Database\UnsafeMigrationDownException;
use Edufy\Kernel\Json\DuplicateJsonKeyException;
use Edufy\Kernel\Json\JcsCanonicalizer;
use Edufy\Kernel\Json\JcsDigest;
use Edufy\Kernel\Money\MoneyAmount;
use Edufy\Kernel\Money\ZeroFloatAssertion;
use Edufy\Kernel\Problem\DomainProblem;
use Edufy\Kernel\Problem\ProblemCategory;
use Edufy\Kernel\Sql\SqlStatementAnalyzer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FlexCrmPrimitivesTest extends TestCase
{
    public function test_jcs_canonicalizer_sorts_keys_and_rejects_duplicates(): void
    {
        $jcs = new JcsCanonicalizer;
        self::assertSame('{"a":1,"b":2}', $jcs->canonicalize('{"b": 2, "a": 1}'));
        self::assertStringStartsWith('jcs-sha256-v1:', JcsDigest::hashJson('{"a":1}'));

        $this->expectException(DuplicateJsonKeyException::class);
        $jcs->canonicalize('{"a":1,"a":2}');
    }

    public function test_money_and_zero_float(): void
    {
        $a = MoneyAmount::fromDecimalString('10.25', 'RUB');
        $b = MoneyAmount::fromDecimalString('2.75', 'RUB');
        self::assertSame('13.00', $a->add($b)->toDecimalString());

        $this->expectException(InvalidArgumentException::class);
        ZeroFloatAssertion::assertNoFloats(['price' => 1.5]);
    }

    public function test_rls_policy_builder_uses_initplan(): void
    {
        $stmts = RlsPolicyBuilder::enableForceAndTenantPolicies('core', 'items', 'tenant_id', 'app.tenant_id');
        self::assertCount(10, $stmts);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $stmts[0]);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $stmts[1]);
        self::assertStringContainsString('(SELECT NULLIF(pg_catalog.current_setting(', $stmts[3]);
    }

    public function test_sql_statement_analyzer_flags_session_locks_and_zero_seed(): void
    {
        $res = SqlStatementAnalyzer::analyze('SELECT pg_try_advisory_lock(hashtextextended(\'x\', 0)) FROM core.items');
        self::assertTrue($res->hasSessionAdvisoryLock);
        self::assertTrue($res->hasZeroSeedHash);
        self::assertSame('core.items', $res->tables[0]->qualified());
    }

    public function test_migration_down_guard_fails_closed(): void
    {
        MigrationDownGuard::assertAllowed(new MigrationDownGuardConfig('testing', 'app_test', '127.0.0.1', true));

        $this->expectException(UnsafeMigrationDownException::class);
        MigrationDownGuard::assertAllowed(new MigrationDownGuardConfig('production', 'app_test', '127.0.0.1', true));
    }

    public function test_domain_problem_constructs_with_category_and_detail(): void
    {
        $problem = new DomainProblem(ProblemCategory::Validation, 'docs.invalid_payload', 'Bad payload');
        self::assertSame(ProblemCategory::Validation, $problem->category);
        self::assertSame('docs.invalid_payload', $problem->errorCode);
    }
}
