<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * identity.assert_canonical_reference_v1 is identity-owned (tools/bin/db installs the real one for identity_k1); the real
 * function denies a module test LOGIN and a disposable database may lack the identity schema, so K1 triggers of every
 * other service need a double. The one shared place for it (tools/, because packages/* may not name owned objects):
 * the module harness of tools/bin/test registers setUpHook() with ServiceTestCase, so accept() is in place before every
 * database test (except identity's own and group 'k1-real'); a test that needs the K1 denial declares absent($id) or
 * installs reject([...]).
 */
final class CanonicalReferenceDouble
{
    /**
     * ServiceTestCase setUp hook. A present real function (tools/bin/db) never leaks away: inside the test transaction
     * the replacement is rolled back; outside one (DatabaseMigrations, owner fixtures) the returned cleanup restores it.
     *
     * @param  array{service: string, uses: array<string, string>, groups: list<string>, database: bool}  $test
     */
    public static function setUpHook(array $test): ?callable
    {
        $database = array_intersect([RefreshDatabase::class, DatabaseTransactions::class, DatabaseMigrations::class, DatabaseTruncation::class], $test['uses']);
        if ($database === [] || ! $test['database'] || $test['service'] === 'identity' || in_array('k1-real', $test['groups'], true)) {
            return null;
        }
        $real = self::missing() || DB::transactionLevel() > 0 ? null : self::definition();
        self::accept();

        return $real === null ? null : static fn () => DB::unprepared($real);
    }

    public static function missing(): bool
    {
        return DB::selectOne("SELECT to_regprocedure('identity.assert_canonical_reference_v1(uuid)') IS NULL AS missing")->missing;
    }

    /** CREATE OR REPLACE statement of the function as the database holds it now (to restore the real one). */
    public static function definition(): string
    {
        return DB::selectOne("SELECT pg_get_functiondef('identity.assert_canonical_reference_v1(uuid)'::regprocedure) AS def")->def;
    }

    /** Accept every account id except those declared absent(). */
    public static function accept(): void
    {
        DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF position(',' || account_id::text IN coalesce(current_setting('edufy.k1_absent', true), '')) > 0 THEN
        RAISE EXCEPTION 'canonical account % is absent', account_id USING ERRCODE = '23503';
    END IF;
END $$;
SQL);
    }

    /** Declares an account the identity owner does not know (transaction-local): K1 raises 23503, as the owner does. */
    public static function absent(string $id): string
    {
        if (self::missing()) {
            self::accept();
        }
        DB::select("SELECT set_config('edufy.k1_absent', coalesce(current_setting('edufy.k1_absent', true), '') || ',' || ?, true)", [$id]);

        return $id;
    }

    /** @param list<string> $accountIds ids the double rejects as not canonical (everything else is accepted). */
    public static function reject(array $accountIds): void
    {
        DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
        $list = $accountIds === [] ? 'NULL' : implode(',', array_map(static fn (string $id): string => DB::getPdo()->quote($id).'::uuid', $accountIds));
        DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS \$\$ BEGIN IF account_id IN ({$list}) THEN RAISE EXCEPTION 'not canonical'; END IF; END \$\$;
SQL);
    }
}
