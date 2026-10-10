<?php

declare(strict_types=1);

namespace Edufy\Outbox\TestsPgsql;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventEnvelopeCodec;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\Integration\IntegrationClient;
use Edufy\Outbox\OutboxEventBus;
use Edufy\Outbox\OutboxReader;
use Edufy\Outbox\OutboxRelay;
use Edufy\Outbox\OutboxServiceProvider;
use Edufy\Outbox\OwnerAuditLog;
use Edufy\Outbox\Tests\Fixtures\FxLocalProbe;
use Edufy\Outbox\Tests\Fixtures\FxRegistry;
use Edufy\Outbox\Tests\Fixtures\FxThingHappened;
use Edufy\Outbox\Tests\Fixtures\FxVetoRequested;
use Edufy\Runtime\Service;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * B1.1 owner-local outbox/inbox/audit + relay against the REAL `integration` SQL (database/integration/integration.sql)
 * on the run-owned PostgreSQL 16: business rollback removes outbox and audit, relay crash before/after the append,
 * duplicate publish, local handlers once, Cancellable never in the outbox. Role separation and catalog maintenance are
 * proven under the real LOGINs by tools/tests/transport-flow.php (db-clean-install C12); here the run's test user is the
 * service runtime of the fixture service `obpg` and the fixture catalog is inserted by the test as the oracle.
 *   TEST_RUN_ID=<id> tools/bin/test package outbox --suite pgsql
 */
final class OutboxPgsqlTest extends TestCase
{
    private const SCHEMA = 'obpg';

    private const SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    private Application $app;

    private Connection $db;

    private PDO $oracle;

    protected function setUp(): void
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) !== 1) {
            throw new RuntimeException('TEST_RUN_ID is required: run through tools/bin/test package outbox --suite pgsql.');
        }
        $root = dirname(__DIR__).'/storage/framework/testing/runs/'.$run;
        if (trim((string) @file_get_contents($root.'/.edufy-test-run')) !== $run) {
            throw new RuntimeException("Run storage {$root} is missing its marker: run through tools/bin/test.");
        }
        if (getenv('DB_HOST') !== 'pgsql' || (getenv('DB_PORT') ?: '5432') !== '5432' || (string) getenv('DB_URL') !== '') {
            throw new RuntimeException('Only the disposable test PostgreSQL pgsql:5432 is accepted.');
        }
        $database = 'edufy_'.$run.'_test';
        foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $database, 'DB_SCHEMA' => self::SCHEMA,
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $this->app = Service::configure(basePath: $root, id: self::SCHEMA)->create();
        $this->app->useStoragePath($root);
        $this->app->register(OutboxServiceProvider::class);
        $this->app->make(HttpKernel::class)->bootstrap();
        $this->app->instance(EventRegistry::class, FxRegistry::make($this->app));
        $this->db = $this->app['db']->connection();

        $actual = $this->db->selectOne("select current_database() as name, shobj_description(oid, 'pg_database') as marker from pg_database where datname = current_database()");
        if ($actual === null || $actual->name !== $database || $actual->marker !== 'edufy-test-run:'.$run) {
            throw new RuntimeException("Not the run-owned database {$database}: nothing is created.");
        }
        $this->oracle = new PDO('pgsql:host=pgsql;port=5432;dbname='.$database, (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'));
        $this->oracle->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->oracle->exec('create schema '.self::SCHEMA.'; create schema integration');
        $this->oracle->exec('set search_path to integration; '.file_get_contents(dirname(__DIR__).'/database/integration/integration.sql'));
        $this->oracle->exec("insert into int_service_roles values (current_user, 'obpg');
            insert into int_catalog_versions (version, digest, published_by) values (1, 'fixture', current_user);
            insert into int_catalog_events values (1, 'fx.thing.happened', 1, 'obpg');
            insert into int_catalog_subscriptions values (1, 'fx.thing.happened', 1, 'notifications', '".FxRegistry::REMOTE."');
            set search_path to ".self::SCHEMA);
        self::assertSame(0, $this->app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]));
        FxLocalProbe::$seen = [];
    }

    protected function tearDown(): void
    {
        $this->oracle->exec('drop schema if exists '.self::SCHEMA.' cascade; drop schema if exists integration cascade');
        $this->app->flush();
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_SCHEMA', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    public function test_owner_local_ports_are_bound_by_the_outbox_provider(): void
    {
        self::assertInstanceOf(OutboxEventBus::class, $this->app->make(EventBus::class));
        self::assertInstanceOf(OwnerAuditLog::class, $this->app->make(AuditPort::class));
        self::assertContains('outbox:relay', array_keys($this->app->make(ConsoleKernel::class)->all()));
    }

    public function test_business_rollback_removes_outbox_and_audit_and_commit_keeps_both(): void
    {
        try {
            $this->inSchool(function (): void {
                DB::transaction(function (): void {
                    $this->publish();
                    $this->app->make(AuditPort::class)->write(new AuditRecord(action: 'fx.write', schoolId: self::SCHOOL));
                    throw new RuntimeException('business failure');
                });
            });
            self::fail('the business transaction did not fail');
        } catch (RuntimeException $e) {
            self::assertSame('business failure', $e->getMessage());
        }
        self::assertSame([0, 0], [$this->rows('domain_event_outbox'), $this->rows('audit_log')]);

        $this->inSchool(fn () => DB::transaction(function (): void {
            $this->publish();
            $this->app->make(AuditPort::class)->write(new AuditRecord(action: 'fx.write', schoolId: self::SCHOOL));
        }));
        self::assertSame([1, 1], [$this->rows('domain_event_outbox'), $this->rows('audit_log')]);
        self::assertSame('pending', $this->scalar('select status from domain_event_outbox'));
    }

    public function test_publish_requires_the_business_transaction_and_a_veto_event_is_never_an_outbox_event(): void
    {
        foreach ([fn () => $this->inSchool(fn () => $this->publish()),
            fn () => $this->inSchool(fn () => DB::transaction(fn () => $this->app->make(EventBus::class)->publish(
                new FxVetoRequested($this->app->make(TenantContext::class), $this->app->make(EventRegistry::class), ['thing_id' => self::uuid()]))))] as $call) {
            try {
                $call();
                self::fail('published outside the rules');
            } catch (LogicException $e) {
                self::assertSame('Outbox требует транзакцию доменной записи и свершившийся факт.', $e->getMessage());
            }
        }
        self::assertSame(0, $this->rows('domain_event_outbox'));
    }

    public function test_relay_appends_once_marks_the_outbox_and_delivers_the_local_subscriber_once(): void
    {
        $id = $this->committed();

        self::assertSame(1, $this->relay()->sweep());

        self::assertSame([1, 1], [$this->rows('integration.int_events'), $this->rows('integration.int_deliveries')]);
        self::assertSame(FxRegistry::REMOTE, $this->scalar('select consumer_key from integration.int_deliveries'));
        self::assertSame(['delivered', 1], [$this->scalar('select status from domain_event_outbox'), (int) $this->scalar('select catalog_version from domain_event_outbox where appended_at is not null')]);
        self::assertSame([$id], FxLocalProbe::$seen);
        self::assertSame(0, $this->relay()->sweep(), 'a delivered event is not claimed again');
        $envelope = json_decode((string) $this->scalar('select envelope from integration.int_events'), true);
        self::assertSame(['obpg', 'fx.thing.happened', 1, 'school', 'event.delivery'], [$envelope['producer'], $envelope['name'], $envelope['version'], $envelope['scope']['type'], $envelope['scope']['purpose']]);
    }

    public function test_crash_after_the_append_before_the_mark_repeats_the_append_without_a_second_delivery(): void
    {
        $id = $this->committed();
        $row = $this->oracle->query('select * from domain_event_outbox')->fetch(PDO::FETCH_ASSOC);
        $envelope = EventEnvelopeCodec::encode(new EventEnvelopeData(eventId: $id, name: 'fx.thing.happened', schemaVersion: 1,
            occurredAt: new \DateTimeImmutable($row['occurred_at']), schoolId: self::SCHOOL, actor: ['type' => 'system', 'id' => null],
            payload: json_decode($row['payload'], true)), 'obpg');
        // The crashed relay: append done, the owner outbox was never marked.
        $this->app->make(IntegrationClient::class)->append($envelope, self::SCHOOL);
        self::assertSame([1, null], [$this->rows('integration.int_deliveries'), $this->scalar('select appended_at from domain_event_outbox')]);

        $this->relay()->sweep();

        self::assertSame([1, 1], [$this->rows('integration.int_events'), $this->rows('integration.int_deliveries')]);
        self::assertSame('delivered', $this->scalar('select status from domain_event_outbox'));
        self::assertSame([$id], FxLocalProbe::$seen);
    }

    public function test_crash_before_the_append_retries_with_backoff_and_then_appends_once(): void
    {
        $id = $this->committed();
        $this->oracle->exec('delete from integration.int_service_roles'); // the append fails (42501) before anything is written

        $this->relay()->sweep();

        self::assertSame(['pending', 1, 0], [$this->scalar('select status from domain_event_outbox'), (int) $this->scalar('select attempts from domain_event_outbox'), $this->rows('integration.int_events')]);
        self::assertSame([], FxLocalProbe::$seen, 'no local delivery before the durable append');
        $this->oracle->exec("insert into integration.int_service_roles values (current_user, 'obpg'); update domain_event_outbox set next_attempt_at = now() - interval '1 second'");

        $this->relay()->sweep();

        self::assertSame([1, 1, 'delivered'], [$this->rows('integration.int_events'), $this->rows('integration.int_deliveries'), $this->scalar('select status from domain_event_outbox')]);
        self::assertSame([$id], FxLocalProbe::$seen);
    }

    public function test_a_duplicate_publication_of_the_same_event_creates_no_second_delivery_or_effect(): void
    {
        $id = $this->committed();
        $this->relay()->sweep();
        // The same event relayed again (e.g. a restored backup of the owner outbox).
        $this->oracle->exec("update domain_event_outbox set status = 'pending', delivered_at = null, appended_at = null, catalog_version = null, next_attempt_at = now() - interval '1 second'");

        self::assertSame(1, $this->relay()->sweep());

        self::assertSame([1, 1, 1], [$this->rows('integration.int_events'), $this->rows('integration.int_deliveries'), $this->rows('domain_event_inbox')]);
        self::assertSame([$id], FxLocalProbe::$seen, 'the owner-local inbox deduplicates the local effect');
        self::assertSame('delivered', $this->scalar('select status from domain_event_outbox'));
    }

    public function test_outbox_reader_reads_the_own_outbox_in_platform_context_only(): void
    {
        $this->committed();
        $reader = $this->app->make(OutboxReader::class);
        $tenant = $this->app->make(TenantContext::class);

        self::assertCount(1, $tenant->runPlatform(fn () => $reader->payloadsByName('fx.thing.happened')));
        $this->expectException(LogicException::class);
        $tenant->runForSchool(self::SCHOOL, fn () => $reader->payloadsByName('fx.thing.happened'));
    }

    private function relay(): OutboxRelay
    {
        return $this->app->make(OutboxRelay::class);
    }

    private function committed(): string
    {
        return $this->inSchool(fn () => DB::transaction(fn (): string => $this->publish()));
    }

    private function publish(): string
    {
        $event = new FxThingHappened($this->app->make(TenantContext::class), $this->app->make(EventRegistry::class), ['thing_id' => self::uuid(), 'count' => 3]);
        $this->app->make(EventBus::class)->publish($event);

        return $event->eventId;
    }

    private function inSchool(callable $operation): mixed
    {
        return $this->app->make(TenantContext::class)->runForSchool(self::SCHOOL, $operation);
    }

    private function rows(string $table): int
    {
        return (int) $this->scalar("select count(*) from {$table}");
    }

    private function scalar(string $sql): mixed
    {
        return $this->oracle->query($sql)->fetchColumn();
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x70);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
