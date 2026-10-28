<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Analytics\Application\Ports\Ai\ParentDigestArtifactData;
use Analytics\Application\Ports\Ai\ParentDigestArtifactReader;
use Analytics\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Infrastructure\Messaging\SanctionEventsConsumer;
use Contingent\Infrastructure\Messaging\SanctionEventsSubscription;
use Contingent\Infrastructure\Moderation\SanctionProjectionBootstrap;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\ParentDigestReader;
use Journal\Contracts\ParentVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Domain\Models\School;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Isolated runtime LOGINs and production registries; no subscription overlay or production database. */
final class SanctionProductionWiringTest extends ServiceTestCase
{
    use CommittedDatabase;

    private ?OwnerApplications $owners = null;

    private string $school;

    private string $other;

    private string $user;

    private string $bystander;

    private array $savedEnv = [];

    private bool $serving = false;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        $this->owners = new OwnerApplications;
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertFalse(class_exists('Moderation\\Domain\\Models\\Sanction'));
        $this->school = School::factory()->create()->id;
        $this->other = School::factory()->create()->id;
        [$this->user, $this->bystander] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        foreach ([$this->school, $this->other] as $school) {
            $this->scope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $this->user]));
        }
        $this->scope($this->school, fn () => SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->bystander]));
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        // The deliberate default-off test leaves a pending publication. Keep it out of later cases' claims.
        OwnerRuntimeFixture::resetTransport('moderation');
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        DB::purge('sanction_operator');
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_default_off_retains_real_delivery_and_flag_alone_cannot_admit_production(): void
    {
        self::assertFalse(config('contingent.sanction_events_enabled'));
        self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities'][SanctionEventsSubscription::CAPABILITY]['available']);
        $registry = app(EventRegistry::class);
        $owner = json_decode(file_get_contents(dirname(__DIR__, 6).'/modules/moderation/Moderation/resources/events-registry.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (SanctionEventsConsumer::VERSIONS as $name => $version) {
            $entry = $registry->definition($name, $version);
            self::assertSame([], $entry['emitters']);
            self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], $entry['subscribers']);
            $source = array_values(array_filter($owner['events'], static fn (array $e): bool => $e['name'] === $name && $e['schema_version'] === $version))[0];
            self::assertSame($source['payload_fields'], $entry['payload_fields']);
        }
        $issue = $this->produce('issue');
        $before = $this->staff($this->school);
        $this->assertUnavailable();
        // The production sweep discovers no available sanction handler while off: no claim or retry budget spent.
        $this->admitDigestSweepHandler();
        $keys = (new \ReflectionMethod(Relay::class, 'localConsumerKeys'))->invoke(app(Relay::class));
        self::assertNotContains(SanctionEventsConsumer::CONSUMER_KEY, $keys);
        self::assertSame(0, $this->delivery($issue['event_id'])->attempts);
        $this->consume($issue['event_id'], 'pending'); // Explicit delivery also fails closed, with no inbox claim.
        self::assertSame(0, $this->inboxCount());
        self::assertSame($before, $this->staff($this->school));
        config()->set('contingent.sanction_events_enabled', true);
        $this->app['env'] = 'production';
        try {
            $this->assertUnavailable();
        } finally {
            $this->app['env'] = 'testing';
        }
        foreach (['true', 1] as $value) {
            config()->set('contingent.sanction_events_enabled', $value);
            $this->assertUnavailable();
        }
        self::assertSame($before, $this->staff($this->school));
    }

    public function test_opt_in_requires_both_bootstraps_then_retries_replays_and_isolates_school(): void
    {
        config()->set('contingent.sanction_events_enabled', true);
        config()->set('contingent.sanction_projection_complete', true); // A legacy boolean is never coverage.
        $other = $this->staff($this->other);
        $bystander = $this->staff($this->school, $this->bystander);
        $before = $this->staff($this->school);
        $issue = $this->produce('issue');
        $this->consume($issue['event_id'], 'pending');
        self::assertSame(0, $this->inboxCount());
        self::assertSame($before, $this->staff($this->school));
        $this->catchUp([$this->school]);
        OwnerRuntimeFixture::due($issue['event_id']);
        $this->consume($issue['event_id'], 'pending');
        self::assertSame(0, $this->inboxCount());
        self::assertSame($before, $this->staff($this->school));
        $this->catchUp([null]);
        OwnerRuntimeFixture::due($issue['event_id']);
        $this->consume($issue['event_id'], 'completed');
        self::assertFalse($this->staff($this->school)['is_active']);
        self::assertNotNull($this->staff($this->school)['sanction_restore_token']);
        $inactive = $this->staff($this->school);
        $this->replay($issue['event_id']);
        self::assertSame($inactive, $this->staff($this->school));
        self::assertSame(1, $this->inboxCount());

        $terminal = $this->produce('revoke', $issue['sanction']);
        $this->consume($terminal['event_id'], 'pending');
        self::assertSame(1, $this->inboxCount());
        self::assertSame($inactive, $this->staff($this->school));
        self::assertSame(1, $this->scope($this->school, fn () => StaffSanction::query()->findOrFail($issue['sanction'])->sanction_revision));
        $this->catchUp([$this->school, null]);
        OwnerRuntimeFixture::due($terminal['event_id']);
        $this->consume($terminal['event_id'], 'completed');
        self::assertTrue($this->staff($this->school)['is_active']);
        self::assertNull($this->staff($this->school)['sanction_restore_token']);
        $restored = $this->staff($this->school);
        $this->replay($terminal['event_id']);
        self::assertSame($restored, $this->staff($this->school));
        self::assertSame(2, $this->inboxCount());
        self::assertSame($other, $this->staff($this->other));
        self::assertSame($bystander, $this->staff($this->school, $this->bystander));
        config()->set('contingent.sanction_events_enabled', false);
        $this->assertUnavailable();
    }

    #[DataProvider('terminalEvents')]
    public function test_exact_expiry_and_appeal_subscriptions_restore_only_after_owner_catchup(string $operation): void
    {
        config()->set('contingent.sanction_events_enabled', true);
        $other = $this->staff($this->other);
        $issue = $this->produce('issue', expiring: $operation === 'expire');
        $this->catchUp([$this->school, null]);
        $this->consume($issue['event_id'], 'completed');
        self::assertFalse($this->staff($this->school)['is_active']);
        $terminal = $this->produce($operation, $issue['sanction']);
        if ($operation === 'appeal') {
            // Overturn also emits a revoke at the same owner revision. Exercise appeal first;
            // the sibling is a legitimate later stale delivery, not another membership effect.
            OwnerRuntimeFixture::postponeDeliveriesOf('moderation.sanction.revoked', $issue['sanction'], SanctionEventsConsumer::CONSUMER_KEY, now()->addHour()->toDateTimeString());
        }
        $this->consume($terminal['event_id'], 'pending');
        self::assertSame(1, $this->inboxCount());
        $this->catchUp([$this->school, null]);
        OwnerRuntimeFixture::due($terminal['event_id']);
        $this->consume($terminal['event_id'], 'completed');
        self::assertTrue($this->staff($this->school)['is_active']);
        $restored = $this->staff($this->school);
        $this->replay($terminal['event_id']);
        self::assertSame($restored, $this->staff($this->school));
        self::assertSame($other, $this->staff($this->other));
    }

    public static function terminalEvents(): array
    {
        return ['expired.v1' => ['expire'], 'appeal.resolved.v2' => ['appeal']];
    }

    public function test_catchup_before_old_issue_acknowledges_it_without_deactivation_or_transport_gap(): void
    {
        config()->set('contingent.sanction_events_enabled', true);
        $before = $this->staff($this->school);
        $issue = $this->produce('issue');
        $terminal = $this->produce('revoke', $issue['sanction']);
        $this->catchUp([$this->school, null]);
        // Both events are pending, but the authoritative projection already contains the terminal revision.
        self::assertSame(2, app(Relay::class)->consumeLocal(SanctionEventsConsumer::CONSUMER_KEY));
        self::assertSame('completed', $this->delivery($issue['event_id'])->state);
        self::assertSame('completed', $this->delivery($terminal['event_id'])->state);
        self::assertSame($before, $this->staff($this->school));
        self::assertSame(2, $this->inboxCount());
    }

    public function test_existing_pinned_catalog_requires_exact_moderation_maintenance_opt_in(): void
    {
        $admin = DB::connection('fixture_admin');
        // The module process receives only the service runtime secret. Adopt the provisioned maintenance LOGIN
        // through the run administrator; never rotate that shared password (NoSharedRolePasswordRotationTest).
        config()->set('database.connections.sanction_operator', array_replace($admin->getConfig(), [
            'name' => 'sanction_operator',
        ]));
        $operator = DB::connection('sanction_operator');
        $operator->statement('SET SESSION AUTHORIZATION moderation_maintenance');
        $operator->statement('SET ROLE NONE');
        self::assertSame('moderation_maintenance', $operator->selectOne('SELECT session_user AS login')->login);
        foreach (SanctionEventsConsumer::VERSIONS as $name => $version) {
            OwnerRuntimeFixture::resetCatalogRecipients('moderation', $name, $version);
            $sql = 'SELECT integration.reconcilerecipients(?, ?, ?::integer, ?::text[], ?::boolean)::text AS result';
            $args = ['moderation', $name, $version, '{'.SanctionEventsConsumer::CONSUMER_KEY.'}', 'false'];
            $dry = json_decode($operator->selectOne($sql, $args)->result, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], $dry['missing']);
            self::assertSame([], $dry['added']);
            self::assertSame([], OwnerRuntimeFixture::catalogRecipients('moderation', $name, $version));
            foreach ([DB::connection(), $operator] as $caller) {
                $invalid = $args;
                if ($caller === $operator) {
                    $invalid[3] = '{school.unapproved}';
                }
                try {
                    $caller->selectOne($sql, $invalid);
                    self::fail('Runtime or unapproved recipient must not reconcile.');
                } catch (QueryException $error) {
                    self::assertSame($caller === $operator ? '22023' : '42501', $error->errorInfo[0]);
                }
            }
            $args[4] = 'true';
            $result = json_decode($operator->selectOne($sql, $args)->result, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], $result['added']);
            self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], OwnerRuntimeFixture::catalogRecipients('moderation', $name, $version));
            self::assertSame([], json_decode($operator->selectOne($sql, $args)->result, true, flags: JSON_THROW_ON_ERROR)['added']);
        }
        foreach (['moderation.sanction.issued', 'moderation.appeal.resolved'] as $legacy) {
            try {
                $operator->selectOne($sql, ['moderation', $legacy, 1, '{'.SanctionEventsConsumer::CONSUMER_KEY.'}', 'true']);
                self::fail('Legacy event versions must not gain the sanction consumer.');
            } catch (QueryException $error) {
                self::assertSame('22023', $error->errorInfo[0]);
            }
        }
    }

    public function test_contract_export_preserves_exact_versions_and_refuses_undeclared_consumers(): void
    {
        $root = dirname(__DIR__, 6);
        $directory = storage_path('framework/testing/runs/'.getenv('TEST_RUN_ID').'/sanction-contracts');
        foreach (['moderation.sanction.issued' => [1, 2], 'moderation.appeal.resolved' => [1, 2],
            'moderation.sanction.expired' => [1], 'moderation.sanction.revoked' => [1]] as $name => $versions) {
            foreach ($versions as $version) {
                $path = 'moderation/events/'.$name.'/v'.$version.'.schema.json';
                if (! is_dir(dirname($directory.'/'.$path))) {
                    mkdir(dirname($directory.'/'.$path), 0777, true);
                }
                copy($root.'/contracts/'.$path, $directory.'/'.$path);
            }
        }
        $run = new Process([PHP_BINARY, $root.'/tools/bin/contracts', 'export', '--write', '--dir='.$directory]);
        $run->run();
        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        $export = json_decode(file_get_contents($directory.'/moderation/events/asyncapi.generated.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['moderation.sanction.issued', 'moderation.appeal.resolved'] as $name) {
            self::assertSame(['notifications'], $export['channels'][$name.'.v1']['x-edufy-consumers']);
            self::assertSame(['school'], $export['channels'][$name.'.v2']['x-edufy-consumers']);
        }
        $path = $directory.'/moderation/events/moderation.sanction.issued/v2.schema.json';
        $schema = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $schema['x-edufy-consumers'] = ['ai'];
        file_put_contents($path, json_encode($schema, JSON_THROW_ON_ERROR));
        $run->run();
        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('exact event consumers must narrow declared service consumers', $run->getOutput().$run->getErrorOutput());
    }

    /**
     * A narrowed application suite still lists Analytics digest as a local handler. Enumeration only
     * constructs it; these ports are absent because Analytics and Journal are outside the suite closure.
     */
    private function admitDigestSweepHandler(): void
    {
        if (! $this->app->bound(ParentRelationshipReader::class)) {
            $this->app->bind(ParentRelationshipReader::class, static fn (): ParentRelationshipReader => new class implements ParentRelationshipReader
            {
                public function parentsForStudents(array $studentIds): array
                {
                    return [];
                }
            });
        }
        if (! $this->app->bound(ParentDigestReader::class)) {
            $this->app->bind(ParentDigestReader::class, static fn (): ParentDigestReader => new class implements ParentDigestReader
            {
                public function openDisputeCount(string $studentId, ?string $schoolId): int
                {
                    return 0;
                }

                public function pendingHomeworkCount(string $studentId, ?string $schoolId): int
                {
                    return 0;
                }

                public function markTimestamp(string $markId): ?DateTimeImmutable
                {
                    return null;
                }

                public function markTimestamps(array $markIds): array
                {
                    return [];
                }

                public function markIdsForStudent(string $studentId, ?string $schoolId): array
                {
                    return [];
                }
            });
        }
        if (! $this->app->bound(ParentVisibility::class)) {
            $this->app->bind(ParentVisibility::class, static fn (): ParentVisibility => new class implements ParentVisibility
            {
                public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
                {
                    return [];
                }

                public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
                {
                    return [];
                }
            });
        }
        if (! $this->app->bound(ParentDigestArtifactReader::class)) {
            $this->app->bind(ParentDigestArtifactReader::class, static fn (): ParentDigestArtifactReader => new class implements ParentDigestArtifactReader
            {
                public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData
                {
                    return new ParentDigestArtifactData(null, null, null);
                }
            });
        }
    }

    private function assertUnavailable(): void
    {
        try {
            app(EventRegistry::class)->subscriber(SanctionEventsConsumer::CONSUMER_KEY);
            self::fail('Unadmitted subscription must be unavailable.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString(SanctionEventsSubscription::CAPABILITY, $error->getMessage());
        }
    }

    private function produce(string $operation, ?string $sanction = null, bool $expiring = false): array
    {
        $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/sanction-producer.php', [
            'operation' => $operation, 'school' => $this->school, 'user' => $this->user, 'sanction' => $sanction,
            'production_registry' => true, 'expiring' => $expiring,
        ]);
        self::assertSame('moderation_runtime', $result['login']);
        self::assertFalse($result['foreign_consumer_loaded']);
        self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], $result['production_subscribers']);
        self::assertTrue($result['relayed']);

        return $result;
    }

    private function catchUp(array $scopes): void
    {
        if (! $this->serving) {
            $secret = bin2hex(random_bytes(24));
            $url = $this->owners->serve('moderation', [['caller' => 'school', 'sha256' => hash('sha256', $secret), 'testing' => true,
                'operations' => ['moderation.sanctions.snapshot', 'moderation.sanctions.changes',
                    'moderation.sanctions.platform_snapshot', 'moderation.sanctions.platform_changes']]]);
            foreach (['SCHOOL_MODERATION_URL' => $url, 'SCHOOL_MODERATION_CREDENTIAL' => $secret] as $name => $value) {
                $this->savedEnv[$name] = getenv($name);
                putenv($name.'='.$value);
            }
            $this->serving = true;
        }
        // Resolve the actual production source binding, with explicit test-only owner grants.
        $bootstrap = app(SanctionProjectionBootstrap::class);
        foreach ($scopes as $school) {
            $this->scope($school, function () use ($bootstrap, $school): void {
                $bootstrap->restart($school);
                for ($page = 0; $page < 4; $page++) {
                    $phase = $bootstrap->advance($school, 10);
                    if ($phase === 'complete') {
                        break;
                    }
                }
                self::assertSame('complete', $phase);
            });
        }
    }

    private function consume(string $event, string $state): void
    {
        self::assertSame(1, app(Relay::class)->consumeLocal(SanctionEventsConsumer::CONSUMER_KEY));
        self::assertSame($state, $this->delivery($event)->state);
    }

    private function replay(string $event): void
    {
        self::assertSame(1, OwnerRuntimeFixture::replayDeliveries($event, [SanctionEventsConsumer::CONSUMER_KEY]));
        $this->consume($event, 'completed');
    }

    private function delivery(string $event): object
    {
        $rows = array_values(array_filter(OwnerRuntimeFixture::deliveries($event), static fn (object $row): bool => $row->consumer_key === SanctionEventsConsumer::CONSUMER_KEY));
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function inboxCount(): int
    {
        return DB::table('carrier_inbox')->where('consumer_key', SanctionEventsConsumer::CONSUMER_KEY)->count();
    }

    private function staff(string $school, ?string $user = null): array
    {
        return $this->scope($school, fn () => SchoolStaff::query()->where('user_id', $user ?? $this->user)->sole()->getAttributes());
    }

    private function scope(?string $school, callable $work): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $work);
    }
}
