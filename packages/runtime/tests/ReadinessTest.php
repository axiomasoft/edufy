<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\Tenancy\TenantSqlGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadinessTest extends TestCase
{
    use BootsRuntimeApp;

    private CarrierFixtureConnection $db;

    /** A service with a schema whose default connection is the fixture; the outbox/inbox tables are optional. */
    private function schemaApp(?int $age = null, int $dead = 0, bool $inbox = false): Application
    {
        $app = $this->app('school');
        $this->db = CarrierFixtureConnection::install($app);
        if ($age !== null) {
            $this->db->withOutbox(pending: 3, delivering: 1, dead: $dead, oldest: $age);
        }
        if ($inbox) {
            $this->db->withInbox(total: 42, recent: 5);
        }

        return $app;
    }

    /** @return array<string, mixed> */
    private function ready(Application $app, int $status): array
    {
        $response = $this->get($app, '/ready');
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/json', $response->headers->get('Content-Type'));

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_ready_answers_200_with_process_database_and_outbox_checks(): void
    {
        $body = $this->ready($this->schemaApp(age: 12), 200);

        self::assertSame([
            'status' => 'ready',
            'service' => 'school',
            'checks' => [
                'process' => ['status' => 'ok'],
                'database' => ['status' => 'ok'],
                'outbox_age' => ['status' => 'ok', 'seconds' => 12, 'max' => 300],
                'outbox_dead' => ['status' => 'ok', 'count' => 0, 'max' => 0],
            ],
        ], $body);
    }

    public function test_up_stays_liveness_and_does_not_touch_the_database(): void
    {
        $app = $this->schemaApp(age: 9999, dead: 7);
        $this->db->failPing = true;

        $response = $this->get($app, '/up');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->db->queries);
    }

    public function test_outbox_age_over_the_default_threshold_is_503(): void
    {
        $app = $this->schemaApp(age: 300);
        self::assertSame('ok', $this->ready($app, 200)['checks']['outbox_age']['status']);

        $this->db->outbox->oldest = 301;
        $body = $this->ready($app, 503);

        self::assertSame('not_ready', $body['status']);
        self::assertSame(['status' => 'fail', 'seconds' => 301, 'max' => 300], $body['checks']['outbox_age']);
        self::assertSame('ok', $body['checks']['outbox_dead']['status']);
    }

    public function test_outbox_max_age_seconds_is_configurable(): void
    {
        $app = $this->schemaApp(age: 400);
        $app['config']->set('runtime.readiness.outbox_max_age_seconds', 600);
        self::assertSame(['status' => 'ok', 'seconds' => 400, 'max' => 600], $this->ready($app, 200)['checks']['outbox_age']);

        $app['config']->set('runtime.readiness.outbox_max_age_seconds', 399);
        self::assertSame(['status' => 'fail', 'seconds' => 400, 'max' => 399], $this->ready($app, 503)['checks']['outbox_age']);
    }

    public function test_dead_letters_over_the_default_threshold_are_503(): void
    {
        $body = $this->ready($this->schemaApp(age: 1, dead: 1), 503);

        self::assertSame(['status' => 'fail', 'count' => 1, 'max' => 0], $body['checks']['outbox_dead']);
        self::assertSame('ok', $body['checks']['outbox_age']['status']);
    }

    public function test_dead_max_is_configurable(): void
    {
        $app = $this->schemaApp(age: 1, dead: 2);
        $app['config']->set('runtime.readiness.dead_max', 2);
        self::assertSame(['status' => 'ok', 'count' => 2, 'max' => 2], $this->ready($app, 200)['checks']['outbox_dead']);

        $app['config']->set('runtime.readiness.dead_max', 1);
        self::assertSame(['status' => 'fail', 'count' => 2, 'max' => 1], $this->ready($app, 503)['checks']['outbox_dead']);
    }

    public function test_service_without_an_outbox_or_diagnostics_function_reports_database_readiness(): void
    {
        $body = $this->ready($this->schemaApp(), 200);

        self::assertSame(['process' => ['status' => 'ok'], 'database' => ['status' => 'ok']], $body['checks']);
        self::assertCount(1, $this->db->queries);
        self::assertStringContainsString('integration.consumer_diagnostics_v1()', $this->db->queries[0]);
    }

    public function test_ready_reports_healthy_consumer_checks(): void
    {
        $app = $this->schemaApp(age: 12);
        $this->db->withConsumerDeliveries(pendingReady: 2, oldestPendingAgeSeconds: 10);

        $body = $this->ready($app, 200);

        self::assertSame('ready', $body['status']);
        self::assertSame([
            'process' => ['status' => 'ok'],
            'database' => ['status' => 'ok'],
            'outbox_age' => ['status' => 'ok', 'seconds' => 12, 'max' => 300],
            'outbox_dead' => ['status' => 'ok', 'count' => 0, 'max' => 0],
            'consumer_lag' => ['status' => 'ok', 'seconds' => 10, 'max' => 300],
            'consumer_dead' => ['status' => 'ok', 'count' => 0, 'max' => 0],
            'consumer_quarantined' => ['status' => 'ok', 'count' => 0],
            'consumer_gap' => ['status' => 'ok', 'count' => 0],
        ], $body['checks']);
    }

    public function test_consumer_lag_fails_independently_of_outbox_age(): void
    {
        $app = $this->schemaApp(age: 12);
        $this->db->withConsumerDeliveries(pendingReady: 1, oldestPendingAgeSeconds: 301);

        $body = $this->ready($app, 503);
        self::assertSame('not_ready', $body['status']);
        self::assertSame(['status' => 'fail', 'seconds' => 301, 'max' => 300], $body['checks']['consumer_lag']);
        self::assertSame('ok', $body['checks']['outbox_age']['status']);

        $app['config']->set('runtime.readiness.consumer_max_age_seconds', 301);
        self::assertSame('ok', $this->ready($app, 200)['checks']['consumer_lag']['status']);
    }

    public function test_exhausted_consumer_deliveries_fail_even_without_an_outbox(): void
    {
        $app = $this->schemaApp();
        $this->db->withConsumerDeliveries(deadExhausted: 1);

        $checks = $this->ready($app, 503)['checks'];
        self::assertSame(['status' => 'fail', 'count' => 1, 'max' => 0], $checks['consumer_dead']);
        self::assertArrayNotHasKey('outbox_age', $checks);
        self::assertArrayNotHasKey('outbox_dead', $checks);

        $app['config']->set('runtime.readiness.consumer_dead_max', 1);
        self::assertSame(['status' => 'ok', 'count' => 1, 'max' => 1], $this->ready($app, 200)['checks']['consumer_dead']);
    }

    public function test_quarantine_has_its_own_optional_threshold(): void
    {
        $app = $this->schemaApp(age: 12);
        $this->db->withConsumerDeliveries(deadQuarantined: 3);

        $checks = $this->ready($app, 200)['checks'];
        self::assertSame(['status' => 'ok', 'count' => 3], $checks['consumer_quarantined']);
        self::assertSame(['status' => 'ok', 'count' => 0, 'max' => 0], $checks['consumer_dead']);

        $app['config']->set('runtime.readiness.consumer_quarantined_max', 0);
        self::assertSame(['status' => 'fail', 'count' => 3, 'max' => 0], $this->ready($app, 503)['checks']['consumer_quarantined']);
    }

    public function test_out_of_order_gap_does_not_fail_readiness(): void
    {
        $app = $this->schemaApp();
        $this->db->withConsumerDeliveries(pendingOutOfOrder: 50);

        self::assertSame(['status' => 'ok', 'count' => 50], $this->ready($app, 200)['checks']['consumer_gap']);
    }

    public function test_missing_integration_schema_preserves_producer_readiness(): void
    {
        $app = $this->schemaApp(age: 12);
        $this->db->failConsumerSqlState = '3F000';

        $checks = $this->ready($app, 200)['checks'];
        self::assertSame('ok', $checks['outbox_age']['status']);
        self::assertArrayNotHasKey('consumer_lag', $checks);
        self::assertArrayNotHasKey('consumer_deliveries', $checks);
    }

    /** @return iterable<string, array{string}> */
    public static function consumerQueryFailures(): iterable
    {
        yield 'insufficient privilege' => ['42501'];
        yield 'connection failure' => ['08006'];
    }

    #[DataProvider('consumerQueryFailures')]
    public function test_consumer_query_errors_fail_without_leaking_driver_details(string $sqlState): void
    {
        $app = $this->schemaApp(age: 12);
        $this->db->failConsumerSqlState = $sqlState;

        $body = $this->ready($app, 503);
        self::assertSame([
            'status' => 'not_ready',
            'service' => 'school',
            'checks' => [
                'process' => ['status' => 'ok'],
                'database' => ['status' => 'ok'],
                'outbox_age' => ['status' => 'ok', 'seconds' => 12, 'max' => 300],
                'outbox_dead' => ['status' => 'ok', 'count' => 0, 'max' => 0],
                'consumer_deliveries' => ['status' => 'fail'],
            ],
        ], $body);
    }

    public function test_unreachable_database_is_503_without_leaking_the_driver_error(): void
    {
        $app = $this->schemaApp(age: 1);
        $this->db->failPing = true;

        $response = $this->get($app, '/ready');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            ['status' => 'not_ready', 'service' => 'school', 'checks' => ['process' => ['status' => 'ok'], 'database' => ['status' => 'fail']]],
            json_decode((string) $response->getContent(), true),
        );
        self::assertStringNotContainsString('hunter2', (string) $response->getContent());
        self::assertSame([], $this->db->queries);
    }

    public function test_failing_outbox_query_is_503_without_leaking_the_driver_error(): void
    {
        $app = $this->schemaApp(age: 1);
        $this->db->failMetrics = true;

        $response = $this->get($app, '/ready');

        self::assertSame(503, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertSame(['status' => 'fail'], $body['checks']['outbox']);
        self::assertStringNotContainsString('hunter2', (string) $response->getContent());
        self::assertStringNotContainsString('db.internal', (string) $response->getContent());
    }

    public function test_failing_outbox_query_preserves_consumer_checks(): void
    {
        $app = $this->schemaApp(age: 1);
        $this->db->failMetrics = true;
        $this->db->withConsumerDeliveries(pendingReady: 1, deadExhausted: 2, oldestPendingAgeSeconds: 301);

        $checks = $this->ready($app, 503)['checks'];

        self::assertSame(['status' => 'fail'], $checks['outbox']);
        self::assertSame(['status' => 'fail', 'seconds' => 301, 'max' => 300], $checks['consumer_lag']);
        self::assertSame(['status' => 'fail', 'count' => 2, 'max' => 0], $checks['consumer_dead']);
    }

    public function test_service_without_a_schema_reports_the_process_only(): void
    {
        file_put_contents($this->base.'/service.json', json_encode(['id' => 'admin', 'db' => ['schema' => null]]));
        $app = $this->app('admin');
        $this->db = CarrierFixtureConnection::install($app)->withOutbox(pending: 0, delivering: 0, dead: 99, oldest: 99999);
        $this->db->failPing = true;

        $body = $this->ready($app, 200);

        self::assertSame(['status' => 'ready', 'service' => 'admin', 'checks' => ['process' => ['status' => 'ok']]], $body);
        self::assertSame([], $this->db->queries);
    }

    public function test_metrics_command_prints_one_json_document(): void
    {
        $app = $this->schemaApp(age: 12, dead: 2, inbox: true);
        $kernel = $app->make(Kernel::class);

        self::assertSame(0, $kernel->call('runtime:metrics'));

        self::assertSame([
            'service' => 'school',
            'outbox' => ['pending' => 3, 'delivering' => 1, 'dead' => 2, 'oldest_unsent_age_seconds' => 12],
            'inbox' => ['processed_total' => 42, 'processed_last_hour' => 5],
        ], json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_metrics_command_prints_null_for_missing_tables_and_for_a_service_without_schema(): void
    {
        $app = $this->schemaApp();
        $kernel = $app->make(Kernel::class);
        self::assertSame(0, $kernel->call('runtime:metrics'));
        self::assertSame(['service' => 'school', 'outbox' => null, 'inbox' => null], json_decode($kernel->output(), true));
    }

    public function test_metrics_command_of_a_service_without_schema_does_not_query(): void
    {
        file_put_contents($this->base.'/service.json', json_encode(['id' => 'admin', 'db' => ['schema' => null]]));
        $app = $this->app('admin');
        $this->db = CarrierFixtureConnection::install($app)->withOutbox(pending: 1, delivering: 0, dead: 0, oldest: 1);
        $kernel = $app->make(Kernel::class);

        self::assertSame(0, $kernel->call('runtime:metrics'));

        self::assertSame(['service' => 'admin', 'outbox' => null, 'inbox' => null], json_decode($kernel->output(), true));
        self::assertSame([], $this->db->queries);
    }

    /** CarrierMetrics reads carrier_outbox/carrier_inbox, which carry no school_id: the tenant guard must let them through. */
    public function test_tenant_sql_guard_lets_the_carrier_metrics_queries_through(): void
    {
        $app = $this->schemaApp(age: 12, inbox: true);
        $this->ready($app, 200);
        $app->make(Kernel::class)->call('runtime:metrics');
        self::assertCount(4, $this->db->queries);

        $guard = $app->make(TenantSqlGuard::class);
        $schoolA = '01920000-0000-7000-8000-00000000000a';
        $check = function () use ($guard): void {
            foreach ($this->db->queries as $sql) {
                $guard->check($sql, [], $this->db);
            }
        };

        $check();
        $app->make(TenantContext::class)->runFor(new TenantKey('school', $schoolA), $check);
        self::assertTrue(true);
    }

    /** Negative control: the same statement shape on a table with school_id is refused, so the test above can fail. */
    public function test_tenant_sql_guard_still_refuses_a_school_table_with_the_same_statement_shape(): void
    {
        $app = $this->schemaApp(age: 12);
        $this->db->statement('create table school_rows (id text primary key, school_id text, status text)');
        $guard = $app->make(TenantSqlGuard::class);

        $this->expectException(LogicException::class);
        $app->make(TenantContext::class)->runFor(
            new TenantKey('school', '01920000-0000-7000-8000-00000000000a'),
            fn () => $guard->check("select count(*) as pending from school_rows where status in ('pending', 'dead')", [], $this->db),
        );
    }

    /** @return iterable<string, array{0: int, 1: int, 2: int}> */
    public static function readinessMatrix(): iterable
    {
        yield 'fresh and clean' => [0, 0, 200];
        yield 'age at the limit' => [300, 0, 200];
        yield 'age over the limit' => [301, 0, 503];
        yield 'dead over the limit' => [0, 1, 503];
        yield 'both over' => [1000, 5, 503];
    }

    #[DataProvider('readinessMatrix')]
    public function test_readiness_matrix(int $age, int $dead, int $status): void
    {
        $this->ready($this->schemaApp(age: $age, dead: $dead), $status);
    }
}
