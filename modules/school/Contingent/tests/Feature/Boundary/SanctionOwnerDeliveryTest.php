<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Infrastructure\Clients\Moderation\HttpSanctionProjectionSource;
use Contingent\Infrastructure\Messaging\SanctionEventsConsumer;
use Contingent\Infrastructure\Moderation\SanctionProjectionBootstrap;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Tools\Testing\SanctionTransportFixture;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';
require_once dirname(__DIR__, 6).'/tools/testing/SanctionTransportFixture.php';

/** Prepared boundary only: actual owner process/outbox, SQL relay and consumer; no production subscription. */
final class SanctionOwnerDeliveryTest extends ServiceTestCase
{
    use CommittedDatabase;

    private ?OwnerApplications $owners = null;

    private array $outcomes = [];

    private array $failures = [];

    private string $school;

    private string $other;

    private string $manual;

    private string $user;

    private string $bystander;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertFalse(class_exists('Moderation\\Domain\\Models\\Sanction'));
        $this->owners = new OwnerApplications;
        $this->school = School::factory()->create()->id;
        $this->other = School::factory()->create()->id;
        $this->manual = School::factory()->create()->id;
        $accounts = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->user = $accounts[0];
        $this->bystander = $accounts[1];
        foreach ([$this->school, $this->other, $this->manual] as $school) {
            $this->scope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $this->user,
                'is_active' => $school !== $this->manual, 'fired_at' => $school === $this->manual ? '2026-01-01' : null]));
        }
        $this->scope($this->school, fn () => SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->bystander]));
        SanctionTransportFixture::install(function (EventEnvelopeData $event): string {
            try {
                $result = app(SanctionEventsConsumer::class)->handle($event);
            } catch (\Throwable $error) {
                $this->failures[$event->eventId] = $error->getMessage();
                throw $error;
            }
            $this->outcomes[$event->eventId] = $result;

            return $result;
        });
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_school_outbox_delivery_is_isolated_idempotent_and_recovers_after_owner_catchup(): void
    {
        $manual = $this->staff($this->manual);
        $other = $this->staff($this->other);
        $bystander = $this->staff($this->school, $this->bystander);
        $issue = $this->produce('issue', $this->school);
        // Owner-local legacy collaborator is a double: only event delivery can change these rows.
        self::assertTrue($this->staff($this->school)['is_active']);
        $this->consume($issue['event_id'], 'deactivated');
        self::assertFalse($this->staff($this->school)['is_active']);
        self::assertNotNull($this->staff($this->school)['sanction_restore_token']);
        self::assertSame($other, $this->staff($this->other));
        self::assertSame($bystander, $this->staff($this->school, $this->bystander));
        $deactivated = $this->staff($this->school);
        $this->replay($issue['event_id']);
        self::assertSame($deactivated, $this->staff($this->school));
        self::assertSame(1, $this->inboxCount());

        $terminal = $this->produce('revoke', $this->school, $issue['sanction']);
        self::assertSame(2, $terminal['revision']);
        self::assertSame(1, app(Relay::class)->consumeLocal(SanctionEventsConsumer::CONSUMER_KEY));
        $pending = $this->delivery($terminal['event_id']);
        self::assertSame('pending', $pending->state);
        self::assertStringContainsString('sanction projection is incomplete', $this->failures[$terminal['event_id']] ?? '');
        self::assertSame(1, $this->inboxCount());
        self::assertSame(1, $this->sanction($this->school, $issue['sanction'])->sanction_revision);
        self::assertSame($deactivated, $this->staff($this->school));

        $this->catchUp([$this->school, null]);
        // Loading an authoritative projection must not itself restore staff.
        self::assertSame($deactivated, $this->staff($this->school));
        OwnerRuntimeFixture::due($terminal['event_id']);
        $this->consume($terminal['event_id'], 'restored');
        self::assertTrue($this->staff($this->school)['is_active']);
        self::assertNull($this->staff($this->school)['fired_at']);
        self::assertNull($this->staff($this->school)['sanction_restore_token']);
        self::assertSame($manual, $this->staff($this->manual));
        self::assertSame($other, $this->staff($this->other));
        $restored = $this->staff($this->school);
        $this->replay($terminal['event_id']);
        self::assertSame($restored, $this->staff($this->school));
        self::assertSame(2, $this->inboxCount());
        self::assertFalse($this->sanction($this->school, $issue['sanction'])->restoration_pending);
        $this->receipt($issue, $terminal);
    }

    public function test_real_platform_outbox_preserves_manual_bans_and_recovers_reordered_terminal_delivery(): void
    {
        $manual = $this->staff($this->manual);
        $bystander = $this->staff($this->school, $this->bystander);
        $issue = $this->produce('issue', null);
        $terminal = $this->produce('revoke', null, $issue['sanction']);
        // Only delivery scheduling changes: payload, owner revision and publication remain untouched.
        DB::connection('fixture_admin')->table('integration.deliveries')->where('event_id', $issue['event_id'])
            ->where('consumer_key', SanctionEventsConsumer::CONSUMER_KEY)->update(['available_at' => now()->addHour()]);
        self::assertSame(1, app(Relay::class)->consumeLocal(SanctionEventsConsumer::CONSUMER_KEY));
        self::assertSame('pending', $this->delivery($terminal['event_id'])->state);
        self::assertSame(0, $this->inboxCount());
        self::assertTrue($this->staff($this->school)['is_active']);
        self::assertArrayNotHasKey($terminal['event_id'], $this->outcomes);
        OwnerRuntimeFixture::due($issue['event_id']);
        $this->consume($issue['event_id'], 'deactivated');
        self::assertFalse($this->staff($this->school)['is_active']);
        self::assertFalse($this->staff($this->other)['is_active']);
        self::assertSame($manual, $this->staff($this->manual));
        self::assertSame($bystander, $this->staff($this->school, $this->bystander));
        $deactivated = $this->staff($this->school);
        $this->replay($issue['event_id']);
        self::assertSame($deactivated, $this->staff($this->school));
        $this->catchUp([null]);
        OwnerRuntimeFixture::due($terminal['event_id']);
        $this->consume($terminal['event_id'], 'restored');
        self::assertTrue($this->staff($this->school)['is_active']);
        self::assertTrue($this->staff($this->other)['is_active']);
        self::assertSame($manual, $this->staff($this->manual));
        self::assertSame($bystander, $this->staff($this->school, $this->bystander));
        self::assertSame(2, $this->sanction(null, $issue['sanction'])->sanction_revision);
        $restored = $this->staff($this->school);
        $this->replay($issue['event_id']);
        self::assertSame('stale', $this->delivery($issue['event_id'])->disposition);
        $this->replay($terminal['event_id']);
        self::assertSame($restored, $this->staff($this->school));
        self::assertSame($manual, $this->staff($this->manual));
        self::assertSame(2, $this->inboxCount());
        $this->receipt($issue, $terminal);
    }

    private function produce(string $operation, ?string $school, ?string $sanction = null): array
    {
        $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/sanction-producer.php',
            ['operation' => $operation, 'school' => $school, 'user' => $this->user, 'sanction' => $sanction]);
        self::assertSame('moderation_runtime', $result['login']);
        self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], $result['production_subscribers']);
        self::assertFalse($result['foreign_consumer_loaded']);
        self::assertTrue($result['relayed']);
        self::assertSame(0, $result['transaction_level']);
        self::assertSame($result['sanction'], $result['aggregate_id']);
        self::assertSame($result['revision'], $result['aggregate_revision']);
        self::assertSame($result['revision'], $result['payload']['sanction_revision']);
        self::assertSame($result['status'], $result['payload']['sanction_status']);
        self::assertSame([SanctionEventsConsumer::CONSUMER_KEY], OwnerRuntimeFixture::catalogRecipients('moderation',
            $operation === 'issue' ? 'moderation.sanction.issued' : 'moderation.sanction.revoked', $operation === 'issue' ? 2 : 1));

        return $result;
    }

    private function catchUp(array $scopes): void
    {
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('moderation', [['caller' => 'school', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['moderation.sanctions.snapshot', 'moderation.sanctions.changes',
                'moderation.sanctions.platform_snapshot', 'moderation.sanctions.platform_changes']]]);
        $source = new HttpSanctionProjectionSource(new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('school', 'moderation', $url, $secret, true)),
            static fn (string $purpose, ?string $school): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => $school === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $school, 'purpose' => $purpose]));
        $bootstrap = new SanctionProjectionBootstrap($source, app(TenantContext::class));
        foreach ($scopes as $school) {
            $this->scope($school, function () use ($bootstrap, $school): void {
                $bootstrap->restart($school);
                $phases = [];
                for ($page = 0; $page < 4; $page++) {
                    $phases[] = $bootstrap->advance($school, 10);
                    if (end($phases) === 'complete') {
                        break;
                    }
                }
                self::assertSame('complete', end($phases));
                self::assertContains('replay', $phases);
            });
        }
    }

    private function consume(string $event, string $outcome): void
    {
        self::assertSame(1, app(Relay::class)->consumeLocal(SanctionEventsConsumer::CONSUMER_KEY));
        self::assertSame('completed', $this->delivery($event)->state);
        self::assertSame($outcome, $this->outcomes[$event] ?? null);
    }

    private function replay(string $event): void
    {
        self::assertSame(1, OwnerRuntimeFixture::replayDeliveries($event, [SanctionEventsConsumer::CONSUMER_KEY]));
        self::assertSame(1, app(Relay::class)->consumeLocal(SanctionEventsConsumer::CONSUMER_KEY));
        self::assertSame('completed', $this->delivery($event)->state);
    }

    private function delivery(string $event): object
    {
        $deliveries = array_values(array_filter(OwnerRuntimeFixture::deliveries($event),
            static fn (object $row): bool => $row->consumer_key === SanctionEventsConsumer::CONSUMER_KEY));
        self::assertCount(1, $deliveries);

        return $deliveries[0];
    }

    private function scope(?string $school, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $operation);
    }

    private function staff(string $school, ?string $user = null): array
    {
        return $this->scope($school, fn () => SchoolStaff::query()->where('user_id', $user ?? $this->user)->sole()->getAttributes());
    }

    private function sanction(?string $school, string $id): StaffSanction
    {
        return $this->scope($school, fn () => StaffSanction::query()->findOrFail($id));
    }

    private function inboxCount(): int
    {
        return DB::table('carrier_inbox')->where('consumer_key', SanctionEventsConsumer::CONSUMER_KEY)->count();
    }

    private function receipt(array $issue, array $terminal): void
    {
        fwrite(STDOUT, 'Sanction owner delivery '.json_encode(['producer_login' => $issue['login'], 'consumer_login' => 'school_runtime',
            'issue_event' => $issue['event_id'], 'terminal_event' => $terminal['event_id'], 'sanction' => $issue['sanction'],
            'revision' => $terminal['revision'], 'test_subscription_only' => true, 'coverage' => 'real owner HTTP snapshot and replay'], JSON_THROW_ON_ERROR)."\n");
    }
}
