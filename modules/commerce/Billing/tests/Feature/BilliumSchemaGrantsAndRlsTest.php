<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use Billium\Platform\Data\Installation\PlatformReceipt;
use Billium\Platform\Data\Migration\RoutingScope;
use Edufy\Runtime\Database\ConnectionHygiene;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Module tests normally get an empty, run-marked database. The ACL matrix needs the actual service LOGINs. */
final class BilliumPgFixture
{
    private static array $env = [];

    private static bool $migrated = false;

    public static function install(bool $schemaInstalled = false): void
    {
        $db = DB::connection('pgsql');
        if (self::$env === []) {
            $run = getenv('TEST_RUN_ID');
            $name = $db->scalar('SELECT current_database()');
            if (! $run || $name !== 'edufy_'.$run.'_test' || $db->scalar(
                "SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname=current_database()"
            ) !== 'edufy-test-run:'.$run) {
                throw new LogicException('Billium integration fixture requires the current run-owned module database');
            }
            if ((int) $db->scalar('SHOW server_version_num') < 190000) {
                throw new LogicException('Billium acceptance requires PostgreSQL 19');
            }
            if ($db->scalar("SELECT EXISTS (SELECT FROM pg_database WHERE NOT datistemplate AND datname <> 'postgres'
                AND shobj_description(oid,'pg_database') IS DISTINCT FROM ?)", ['edufy-test-run:'.$run])) {
                throw new LogicException('Billium role fixture requires a dedicated test cluster');
            }
            self::$env = [
                // The Files scanner needs an asynchronous queue when migrate all boots its app.
                'QUEUE_CONNECTION' => 'database',
                'EDUFY_DB_HOST' => $db->getConfig('host'), 'EDUFY_DB_PORT' => (string) $db->getConfig('port'),
                'EDUFY_DB_DATABASE' => $name, 'EDUFY_DB_ADMIN_USER' => $db->getConfig('username'),
                'EDUFY_DB_ADMIN_PASSWORD' => $db->getConfig('password'),
            ];
            $roles = json_decode(self::command('roles'), true, flags: JSON_THROW_ON_ERROR)['roles'];
            // Reprovisioning must preserve the LOGINs the runner issued to sibling owner fixtures.
            $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
            $passwords = array_column($runtimes, 'password', 'username');
            if ($runtime = getenv('EDUFY_TEST_OWNER_RUNTIME')) {
                $passwords[$runtime] = getenv('EDUFY_TEST_OWNER_PASSWORD');
            }
            foreach ($roles as $role) {
                if ($role['login']) {
                    self::$env['EDUFY_DB_PASSWORD_'.strtoupper($role['role'])] = $passwords[$role['role']] ?? bin2hex(random_bytes(24));
                }
            }
            self::command('provision');
        }
        // RefreshDatabase can replace the service tables with administrator-owned copies.
        // Reinstall through the real migrator so its grants and RLS checks use service ownership.
        if (! $schemaInstalled && $db->scalar(<<<'SQL'
            SELECT EXISTS (SELECT FROM pg_catalog.pg_class WHERE oid = to_regclass('commerce.migrations')
                AND pg_catalog.pg_get_userbyid(relowner) = session_user)
            SQL)) {
            $run = getenv('TEST_RUN_ID');
            if (! OwnerAdmission::guardedDatabaseOwner($db) || self::$env['EDUFY_DB_DATABASE'] !== 'edufy_'.$run.'_test') {
                throw new LogicException('Commerce reset requires the guarded module database owner');
            }
            self::$env['EDUFY_DB_DISPOSABLE'] = '1';
            try {
                self::command('reset', 'commerce');
            } finally {
                unset(self::$env['EDUFY_DB_DISPOSABLE']);
            }
            self::$migrated = false;
        }
        if (! $schemaInstalled && ! self::$migrated) {
            self::command('migrate', 'all');
            // Subsequent RefreshDatabase cases must rebuild after committed service fixtures.
            RefreshDatabaseState::$migrated = false;
            self::$migrated = true;
        }
        foreach (['commerce' => 'runtime', 'commerce_maintenance' => 'maintenance'] as $name => $role) {
            $key = "database.connections.{$name}.password";
            $password = self::$env['EDUFY_DB_PASSWORD_COMMERCE_'.strtoupper($role)];
            if (config($key) !== $password) {
                config([$key => $password]);
                DB::purge($name);
            }
        }
    }

    /** Exercise destructive package down() only on the dedicated clean-install database. */
    public static function cleanInstall(callable $test): void
    {
        $db = DB::connection('pgsql');
        if (! OwnerAdmission::guardedDatabaseOwner($db)) {
            throw new LogicException('Clean install requires the guarded module database owner');
        }
        self::install(schemaInstalled: true);
        $run = getenv('TEST_RUN_ID');
        $name = 'edufy_clean_'.$run;
        $previous = self::$env;
        $admin = DB::build(['name' => 'clean_admin'] + $db->getConfig());
        $admin->unprepared("CREATE DATABASE {$name}");
        try {
            $admin->unprepared("COMMENT ON DATABASE {$name} IS 'edufy-test-run:{$run}'");
            self::$env['EDUFY_DB_DATABASE'] = $name;
            self::$env['EDUFY_DB_DISPOSABLE'] = '1';
            self::command('provision');
            self::command('migrate', 'commerce');
            $clean = DB::build(['name' => 'clean_probe', 'database' => $name] + $db->getConfig());
            try {
                $test($clean);
            } finally {
                DB::purge('clean_probe');
            }
        } finally {
            self::$env = $previous;
            $admin->unprepared("DROP DATABASE {$name}");
            DB::purge('clean_admin');
        }
    }

    public static function command(string ...$args): string
    {
        $root = dirname(__DIR__, 5);
        $process = new Process([PHP_BINARY, $root.'/tools/bin/db', ...$args], $root, self::$env, timeout: 600);

        return $process->mustRun()->getOutput();
    }
}

final class BilliumSchemaGrantsAndRlsTest extends TestCase
{
    public function test_installation_catalog_policies_and_repeatable_grants(): void
    {
        BilliumPgFixture::install();
        $db = DB::connection('commerce_maintenance');
        $rows = $db->select("SELECT c.relname,p.polname,c.relrowsecurity,c.relforcerowsecurity
            FROM pg_class c LEFT JOIN pg_policy p ON c.oid=p.polrelid
            WHERE c.relnamespace='commerce'::regnamespace AND starts_with(c.relname,'billium_') AND c.relkind IN ('p','r')");
        self::assertCount(152, $rows);
        $members = [];
        foreach ($rows as $row) {
            self::assertTrue($row->relrowsecurity);
            self::assertFalse($row->relforcerowsecurity);
            $members[$row->polname][] = $row->relname;
        }
        foreach (config('edufy-billing-host.rls.scope_groups') as $group => $definition) {
            self::assertCount($definition['expected_count'], $members[$group]);
            self::assertEqualsCanonicalizing($definition['tables'] ?? array_keys($definition['parents']), $members[$group]);
        }
        self::assertSame(0, $db->scalar("SELECT count(*) FROM (
            SELECT relname FROM pg_class WHERE relnamespace='public'::regnamespace AND starts_with(relname,'billium_')
            UNION ALL SELECT proname FROM pg_proc WHERE pronamespace='public'::regnamespace AND starts_with(proname,'billium_')
            UNION ALL SELECT tgname FROM pg_trigger JOIN pg_class ON tgrelid=pg_class.oid
                WHERE relnamespace='public'::regnamespace AND starts_with(tgname,'billium_')) leak"));
        $catalog = json_decode(file_get_contents(base_path('bootstrap/catalog/data-ownership.json')), true, flags: JSON_THROW_ON_ERROR);
        $expected = array_filter($catalog['objects'], static fn ($o) => str_starts_with($o['name'], 'billium_'));
        $actual = $db->select("SELECT relname AS name FROM pg_class WHERE relnamespace='commerce'::regnamespace
            AND starts_with(relname,'billium_') AND relkind IN ('r','p','v','m','S') UNION ALL
            SELECT proname FROM pg_proc WHERE pronamespace='commerce'::regnamespace AND starts_with(proname,'billium_')");
        self::assertEqualsCanonicalizing(array_column($expected, 'name'), array_column($actual, 'name'));
        BilliumPgFixture::command('grants', 'commerce');
        BilliumPgFixture::command('grants', 'commerce');
        // The privilege matrix opens its own single-slot maintenance connection.
        DB::disconnect('commerce_maintenance');
        BilliumPgFixture::command('matrix');
        $runtime = DB::connection('commerce');
        self::assertSame('commerce_runtime', $runtime->scalar('SELECT current_user'));
        foreach ([
            'SELECT * FROM commerce.billium_feed_bootstrap_pin_auth', 'INSERT INTO commerce.billium_feed_bootstrap_pin_auth DEFAULT VALUES',
            'UPDATE commerce.billium_feed_bootstrap_pin_auth SET lease_ref=lease_ref', 'DELETE FROM commerce.billium_feed_bootstrap_pin_auth',
            'UPDATE commerce.billium_invoice SET seller_ref=seller_ref', 'DELETE FROM commerce.billium_execution_operation',
        ] as $sql) {
            try {
                $runtime->getPdo()->exec($sql);
                self::fail('Runtime unexpectedly allowed '.$sql);
            } catch (\PDOException $e) {
                self::assertSame('42501', $e->errorInfo[0]);
            }
        }
    }

    public function test_scoped_rows_are_invisible_to_other_sellers_and_empty_worker_contexts(): void
    {
        BilliumPgFixture::install();
        $owner = DB::connection('commerce_maintenance');
        $runtime = DB::connection('commerce');
        $installation = 'p51-'.bin2hex(random_bytes(4));
        $a = new Caller('seller:A', 'test', $installation, 'worker');
        $b = new Caller('seller:B', 'test', $installation, 'worker');
        $routes = [];
        $ratings = [];
        foreach ([$a, $b] as $caller) {
            $key = (new RoutingScope($installation, 'test', $caller->sellerRef, 'p51'))->key();
            $routes[$caller->sellerRef] = $key;
            $ratings[$caller->sellerRef] = $this->sellerRows($owner, $caller, $installation);
            $scope = ['installationRef' => $installation, 'sellerRef' => $caller->sellerRef, 'environment' => 'test'];
            $owner->table('billium_authority_route')->insert(['scope_key' => $key, 'executor_ref' => 'p51', 'routing_epoch' => 1]);
            $owner->table('billium_intent_binding')->insert(['scope_key' => $key, 'kind' => 'charge', 'source_context' => 'p51',
                'business_intent_ref' => 'intent', 'operation_ref' => 'op', 'executor_ref' => 'p51', 'routing_epoch' => 1,
                'merchant_account_ref' => 'account', 'binding_revision' => '1', 'command_key' => 'key', 'payload_digest' => 'sha256:'.hash('sha256', $key)]);
            $owner->table('billium_outbox_command')->insert(['command_ref' => $key, 'business_ref' => 'p51', 'owner_module_id' => 'ledger',
                'command_schema' => 'billium.command.v1', 'command_type' => 'p51', 'source_scope' => json_encode($scope),
                'payload_digest' => 'sha256:'.str_repeat('a', 64), 'payload' => '{}']);
            $owner->table('billium_outbox_command_delivery')->insert(['event_id' => $key, 'destination_ref' => 'p51']);
            $owner->table('billium_usage_source_head')->insert(['seller_ref' => $caller->sellerRef, 'environment' => 'test', 'source_ref' => $installation]);
        }
        $owner->table('billium_installation_state')->insert(['installation_ref' => $installation]);
        foreach ([$a, $b] as $caller) {
            $key = $routes[$caller->sellerRef];
            $runtime->transaction(function (Connection $db) use ($caller, $key, $routes, $ratings, $installation): void {
                RlsSessionContext::apply($db, $caller);
                self::assertSame(0, $db->table('billium_authority_route')->count());
                self::assertSame(0, $db->table('billium_intent_binding')->count());
                RlsSessionContext::apply($db, $caller, ['billium.routing_scope_key' => $key]);
                foreach (['billium_authority_route' => 'scope_key', 'billium_intent_binding' => 'scope_key',
                    'billium_outbox_command' => 'command_ref', 'billium_outbox_command_delivery' => 'event_id'] as $table => $column) {
                    self::assertSame([$key], $db->table($table)->whereIn($column, array_values($routes))->pluck($column)->all());
                }
                foreach (['billium_invoice' => 'invoice_ref', 'billium_document_legal' => 'legal_document_ref',
                    'billium_document_delivery' => 'attempt_key', 'billium_rating_booking' => 'obligation_ref'] as $table => $selector) {
                    self::assertSame([$caller->sellerRef], $db->table($table)->where($selector, $installation)->pluck('seller_ref')->all());
                }
                self::assertSame([$ratings[$caller->sellerRef]], $db->table('billium_rating_rated_line')
                    ->whereIn('basis_id', array_values($ratings))->pluck('basis_id')->all());
                self::assertSame([$caller->sellerRef], $db->table('billium_usage_source_head')->where('source_ref', $installation)->pluck('seller_ref')->all());
                self::assertSame(1, $db->table('billium_installation_state')->where('installation_ref', $installation)->count());
                self::assertGreaterThan(0, $db->table('billium_event_contract')->count());
                RlsSessionContext::applyForValues($db, $installation.'-other', $caller->sellerRef, $caller->environment);
                self::assertSame(0, $db->table('billium_installation_state')->where('installation_ref', $installation)->count());
            });
            ConnectionHygiene::resetAll(app('db'));
            self::assertSame(0, (int) $runtime->getPdo()->query('SELECT count(*) FROM commerce.billium_event_contract')->fetchColumn());
            self::assertNull($runtime->scalar("SELECT NULLIF(current_setting('billium.routing_scope_key', true), '')"));
        }
    }

    public function test_worker_reuses_one_connection_without_inheriting_the_previous_seller(): void
    {
        BilliumPgFixture::install();
        $db = DB::connection('commerce');
        $backend = $db->scalar('SELECT pg_backend_pid()');
        $callers = new class implements CallerContext
        {
            public Caller $caller;

            public function current(): Caller
            {
                return $this->caller;
            }
        };
        $this->app->instance(CallerContext::class, $callers);
        $runner = app(OperationRunner::class);
        foreach (['seller:A', 'seller:B'] as $seller) {
            $callers->caller = new Caller($seller, 'test', 'p51-worker', 'worker');
            self::assertSame(0, $db->transactionLevel());
            $outcome = $runner->run(new OperationSpec('worker.scope', $seller, 'test', FinancialMode::RawCustody,
                ModuleOperationClass::HistoricalRead, []), static function () use ($db, $backend, $seller): PlatformReceipt {
                    self::assertSame($backend, $db->scalar('SELECT pg_backend_pid()'));
                    self::assertSame($seller, $db->scalar("SELECT current_setting('billium.seller_ref')"));

                    return new PlatformReceipt('worker.scope', []);
                });
            self::assertTrue($outcome->accepted);
            self::assertNull($db->scalar("SELECT NULLIF(current_setting('billium.seller_ref', true), '')"));
            self::assertNull($db->scalar("SELECT NULLIF(current_setting('billium.installation_ref', true), '')"));
        }
    }

    /** Insert valid FK chains under the fixture owner. Each selector addresses both sellers' rows. */
    private function sellerRows(Connection $db, Caller $caller, string $ref): int
    {
        $scope = ['seller_ref' => $caller->sellerRef, 'environment' => $caller->environment];
        $db->table('billium_invoice')->insert($scope + ['installation_ref' => $caller->installationRef,
            'billing_account_ref' => $ref, 'currency' => 'RUB', 'invoice_ref' => $ref, 'customer_ref' => $ref]);
        $profile = $db->table('billium_document_profile')->insertGetId($scope + [
            'profile_ref' => $ref, 'version' => 1, 'jurisdiction_ref' => 'RU', 'supported_types' => '["invoice"]',
            'numbering_policy' => '{}', 'tax_snapshot_schema' => 'v1', 'correction_policy' => '{}', 'required_fields' => '[]',
            'retention_policy_ref' => $ref, 'seller_snapshot' => '{}', 'is_complete' => true, 'profile_digest' => $ref, 'created_at' => now(),
        ]);
        $basis = ['document_type' => 'invoice', 'economic_ref' => $ref, 'basis_revision' => 1, 'basis_digest' => $ref,
            'profile_id' => $profile, 'profile_version' => 1, 'currency' => 'RUB', 'buyer_snapshot' => '{}',
            'terms_snapshot' => '{}', 'lines_snapshot' => '[]'];
        $finalization = $db->table('billium_document_finalization')->insertGetId($scope + $basis + [
            'finalization_ref' => $ref, 'profile_ref' => $ref, 'finalization_revision' => 1, 'state' => 'draft', 'currency_exponent' => 2,
            'tax_convention' => 'none_declared', 'rounding_mode' => 'half_up', 'discount_tax_order' => 'discount_before_tax',
            'input_digest' => $ref, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $legal = $db->table('billium_document_legal')->insertGetId($scope + $basis + [
            'legal_document_ref' => $ref, 'document_revision' => 1, 'series_ref' => $ref, 'period_key' => '2027', 'sequence_number' => 1,
            'legal_number' => $ref, 'status' => 'issued', 'finalization_id' => $finalization, 'approved_snapshot_digest' => $ref,
            'subtotal_minor' => 100, 'tax_minor' => 0, 'total_minor' => 100, 'seller_snapshot' => '{}', 'tax_snapshot' => '{}',
            'display_metadata' => '{}', 'receipt_ref' => $ref, 'issued_at' => now(),
        ]);
        $db->table('billium_document_delivery')->insert($scope + ['legal_document_id' => $legal, 'attempt_key' => $ref,
            'channel' => 'test', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        $run = $db->table('billium_rating_run')->insertGetId($scope + ['run_ref' => $ref, 'occurrence_ref' => $ref,
            'billing_account_ref' => $ref, 'inputs_digest' => $ref, 'agreement_revision' => '1', 'period_start_micros' => 1,
            'period_end_micros' => 2, 'frozen_inputs' => '{}']);
        $rated = $db->table('billium_rating_rated_basis')->insertGetId($scope + ['basis_ref' => 'rb_'.substr(hash('sha256', $ref), 0, 48),
            'run_id' => $run, 'occurrence_ref' => $ref, 'kind' => 'original', 'currency' => 'RUB', 'currency_exponent' => 2,
            'net_minor' => 100, 'tax_minor' => 0, 'gross_minor' => 100, 'charge_kind' => 'charge', 'inputs_digest' => $ref, 'rated_digest' => $ref]);
        $db->table('billium_rating_booking')->insert($scope + ['basis_id' => $rated, 'outcome' => 'booked', 'obligation_ref' => $ref, 'obligation_basis_ref' => $ref]);
        $db->table('billium_rating_rated_line')->insert(['basis_id' => $rated, 'line_no' => 1, 'component_ref' => $ref,
            'metric_ref' => $ref, 'metric_version' => '1', 'price_ref' => $ref, 'price_version' => 1, 'strategy_id' => $ref,
            'strategy_version' => 1, 'terms_digest' => $ref, 'aggregate_snapshot_digest' => $ref, 'window_start_micros' => 1,
            'window_end_micros' => 2, 'quantity' => 1, 'quantity_scale' => 0, 'raw_amount' => 100, 'commitment_adjustment' => 0,
            'priced_amount' => 100, 'rounding_stage' => 'line', 'rounding_mode' => 'half_up', 'rounding_policy_version' => '1', 'exponent_version' => '1',
            'tax_snapshot_ref' => $ref, 'jurisdiction' => 'RU', 'tax_code' => 'none', 'tax_mode' => 'none', 'tax_rate' => 0,
            'net_minor' => 100, 'tax_minor' => 0, 'gross_minor' => 100, 'residual_minor' => 0, 'intermediates' => '{}', 'line_snapshot' => '{}']);

        return $rated;
    }

    public function test_teardown_rejects_missing_disposable_flag_invalid_id_and_foreign_database(): void
    {
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_01_000100_install_billium_schema.php';
        $old = [getenv('EDUFY_DB_DISPOSABLE'), getenv('TEST_RUN_ID')];
        $manager = DB::getFacadeRoot();
        $base = base_path();
        $db = \Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->times(3)->andReturn($db);
        $db->shouldReceive('selectOne')->times(3)->andReturn(
            (object) ['datname' => 'edufy_clean_other', 'marker' => 'edufy-test-run:other'],
            (object) ['datname' => 'edufy_clean_mine', 'marker' => null],
            (object) ['datname' => 'edufy_clean_mine', 'marker' => 'edufy-test-run:other'],
        );
        $db->shouldNotReceive('transaction', 'unprepared');
        try {
            foreach ([['0', 'mine'], ['1', ''], ['1', 'mine!'], ['1', 'mine'], ['1', 'mine'], ['1', 'mine'],
                ['1', 'mine', false]] as $case) {
                [$flag,$run] = $case;
                if (isset($case[2])) {
                    $this->app->setBasePath($base.'/absent-p51-catalog');
                }
                putenv('EDUFY_DB_DISPOSABLE='.$flag);
                putenv('TEST_RUN_ID='.$run);
                try {
                    $migration->down();
                    self::fail('Run-bound guard accepted a foreign database');
                } catch (LogicException $e) {
                    self::assertSame('Billium schema teardown is forbidden outside the current run-owned disposable clean-install database', $e->getMessage());
                }
            }
        } finally {
            DB::swap($manager);
            $this->app->setBasePath($base);
            foreach (array_combine(['EDUFY_DB_DISPOSABLE', 'TEST_RUN_ID'], $old) as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }
}
