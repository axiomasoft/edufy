<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Infrastructure\Providers\QuotaHierarchyAuthority;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billing\Infrastructure\Tariffler\CommerceWireReserveHandler;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\EdufyCoverageEvidence;
use Billing\Infrastructure\Tariffler\PreparedTarifflerReservePort;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use Billing\Presentation\Internal\BatchEntitlementHandlers;
use Billing\Presentation\Internal\ReservationHandlers;
use DateTimeImmutable;
use Edufy\Outbox\Relay;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\RetryableAtomicIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Edufy\Wire\WireException;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use ReflectionMethod;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

require_once __DIR__.'/TarifflerCatalogAndAuthorityTest.php';

final class MultiLevelQuotaDelegationAndSpilloverTest extends ServiceTestCase
{
    public function test_schools_spend_independently_and_transfer_cannot_overdraw(): void
    {
        $f = new DelegationFixture;
        $pool = $f->ministry('1000');
        $school2 = (string) Str::uuid7();
        foreach ([$f->owner->school => '300', $school2 => '400'] as $school => $limit) {
            $f->edge($f->root, 'school:'.$school, $limit, school: $school);
        }
        $f->useSchool($f->owner->school);
        $f->spend('300', '300');
        self::assertSame(409, $f->reserve('1')->status);
        $f->useSchool($school2);
        $f->spend('400', '400');
        self::assertSame('300', $f->remaining($pool));
        $transfer = ['school_id' => $school2, 'quantity_minor' => '50'];
        $f->ok($f->command('transfer', $transfer));
        self::assertSame('250', $f->remaining($pool));
        self::assertSame(409, $f->command('transfer', array_replace($transfer, ['quantity_minor' => '251']))->status);
    }

    public function test_ministry_region_network_and_school_share_the_ancestor_limit(): void
    {
        $f = new DelegationFixture;
        $pool = $f->ministry('1000');
        $region = 'region:'.($f->region = (string) Str::uuid7());
        $network = 'network:'.($f->network = (string) Str::uuid7());
        $school = 'school:'.$f->owner->school;
        $f->edge($f->root, $region, '90');
        $f->edge($region, $network, '60');
        $f->edge($network, $school, '100');
        $f->useSchool($f->owner->school);
        $this->assertAvailable($f->query, '60');
        $f->spend('60', '60');
        $this->assertAvailable($f->query, '0');
        self::assertSame(409, $f->reserve('1')->status);
        $update = $f->edgePayload($region, $network, '70');
        unset($update['action'], $update['spillover']);
        $f->ok($f->command('sublimit', $update, revision: 1));
        $this->assertAvailable($f->query, '10');
        $f->spend('10', '10');
        self::assertSame('930', $f->remaining($pool));
    }

    public function test_school_tutor_requires_current_role_and_verified_tutor_profile(): void
    {
        $f = new DelegationFixture(schoolSpace: true);
        $pool = $f->ministry('100');
        $school = 'school:'.$f->owner->school;
        $f->edge($f->root, $school, '60');
        $f->edge($school, 'tutor:'.$f->owner->actor, '20');
        $f->query = new AccessQuery(new Ref('edufy', 'space', config('tariffler.space_id')), new Ref('edufy', 'user', $f->owner->actor),
            new Ref('edufy', 'tutor', $f->owner->actor), 'ai.credits', 'school_lesson', seller: new Ref('edufy', 'school', $f->owner->school));
        $f->spend('10', '10');
        $f->tutorVerified = false;
        self::assertSame(409, $f->reserve('1')->status);
        self::assertSame('90', $f->remaining($pool));
    }

    public function test_ranked_spillover_settlement_and_correction_return_unused_credit_to_the_original_pool(): void
    {
        $f = new DelegationFixture;
        $primary = $f->ministry('100');
        $school = $f->owner->school;
        $topup = ['action' => 'school_topup', 'school_id' => $school, 'grant_key' => 'invoice-one', 'quantity_minor' => '50'];
        self::assertSame(403, $f->command('assign', $topup)->status);
        $f->verifiedProfile();
        $secondary = $f->ok($f->command('assign', $topup))['id'];
        $f->edge($f->root, 'school:'.$school, '200', spillover: true);
        $f->useSchool($school);
        $fact = $f->spend('150', '120');
        self::assertSame('0', $f->remaining($primary));
        self::assertSame('30', $f->remaining($secondary));
        $f->correct($fact, '110');
        self::assertSame('40', $f->remaining($secondary));
        self::assertSame('0', $f->remaining($primary));
    }

    public function test_private_school_limits_and_family_wallet_are_isolated_by_context(): void
    {
        $f = new DelegationFixture(schoolSpace: true);
        $f->ministry('100');
        $f->owner->delegated = false;
        $school = 'school:'.$f->owner->school;
        $child = 'student:'.$f->owner->student;
        $denied = $f->command('assign', $f->edgePayload($f->root, $school, '10'));
        self::assertSame(422, $denied->status);
        self::assertSame('private_school_cannot_receive_ministry_delegation', $denied->body['details'][0]['reason']);
        $f->assignRoot($school, 'b2b_private_school');
        $private = $f->ok($f->command('assign', ['action' => 'private_self_pay', 'quantity_minor' => '30',
            'seats_minor' => '3', 'capacity_minor' => '4096', 'grant_key' => 'term']))['id'];
        $class = 'class:'.Str::uuid7();
        $teacher = 'teacher:'.Str::uuid7();
        $f->edge($school, $class, '20');
        $f->edge($class, $teacher, '15');
        $f->edge($teacher, $child, '10', cadence: 'daily');
        $f->query = $f->owner->query('school_lesson', 'student', $f->owner->student);
        $f->spend('10', '10');
        self::assertSame(409, $f->reserve('1')->status);

        $f->assignRoot('parent:'.$f->owner->actor, 'b2c_parent');
        foreach (['family_plan' => '10', 'family_pack' => '30'] as $action => $amount) {
            $family = $f->ok($f->command('assign', ['action' => $action, 'grant_key' => $action, 'quantity_minor' => $amount]))['id'];
        }
        $f->edge($f->root, $child, '20', cadence: 'daily');
        $f->query = $f->owner->query('home_homework', 'student', $f->owner->student);
        $this->assertAvailable($f->query, '20');
        $f->spend('15', '15');
        $this->assertAvailable($f->query, '5');
        self::assertSame('25', $f->remaining($family));
        self::assertSame(['10', '5'], DB::table('trf_grants')->where('pool_id', $family)->orderBy('priority')->pluck('used')->all());
        self::assertSame('20', $f->remaining($private));
        self::assertSame(409, $f->reserve('6')->status);
        $denied = $f->recordWithoutReservation();
        self::assertSame(409, $denied->status, $denied->json());
        self::assertSame('reservation_required', $denied->body['details'][0]['reason']);
    }

    private function assertAvailable(AccessQuery $query, string $expected): void
    {
        $preview = (new ReflectionMethod(ReservationHandlers::class, 'preview'))->invoke(app(ReservationHandlers::class), $query);
        self::assertSame($expected, $preview['max_allowed_credits_minor']);

        $proof = app(AuthorityVerifier::class)->verify($query, DecideAccess::ACTION);
        $wallet = PolicyView::snapshot(app(CatalogStore::class), static function ($db) use ($query, $proof): array {
            $decision = app(DecideAccess::class)->onSnapshot($db, $query, $proof, DecideAccess::ACTION, required: true);

            return (new ReflectionMethod(BatchEntitlementHandlers::class, 'wallet'))->invoke(
                app(BatchEntitlementHandlers::class), $db, $query, $decision, new DateTimeImmutable,
            );
        });
        self::assertSame($expected, $wallet['available_credits_minor']);
    }

    public function test_lock_timeout_at_the_postgres_command_lock_retries_with_one_preparation(): void
    {
        $f = new DelegationFixture;
        $f->ministry('100');
        $f->edge($f->root, 'school:'.$f->owner->school, '50');
        $f->useSchool($f->owner->school);
        $id = (string) Str::uuid7();
        $key = hash('sha256', "commerce\0admin\0".$id);
        $blocker = DB::connection('commerce::direct');
        self::assertNotSame($blocker->scalar('SELECT pg_backend_pid()'), DB::scalar('SELECT pg_backend_pid()'));
        $blocker->selectOne('SELECT pg_advisory_lock(hashtextextended(?,6051))', [$key]);
        $f->onLockTimeout = fn () => $blocker->selectOne('SELECT pg_advisory_unlock(hashtextextended(?,6051))', [$key]);
        try {
            $f->ok($f->reserve('1', $id));
            self::assertSame([1, 2], [$f->prepared, $f->attempts]);
        } finally {
            $blocker->selectOne('SELECT pg_advisory_unlock(hashtextextended(?,6051))', [$key]);
        }
    }

    public function test_revocation_between_prepare_and_execute_refuses_the_frozen_plan(): void
    {
        $f = new DelegationFixture;
        $pool = $f->ministry('100');
        $f->edge($f->root, 'school:'.$f->owner->school, '50');
        $f->useSchool($f->owner->school);
        $f->staleSchool = $f->owner->school;
        self::assertSame(409, $f->reserve('1')->status);
        self::assertSame('100', $f->remaining($pool));
    }

    public function test_retry_rolls_back_the_whole_command_and_reuses_preparation(): void
    {
        $f = new DelegationFixture;
        $f->ministry('1000');
        $f->edge($f->root, 'school:'.$f->owner->school, '300');
        $f->useSchool($f->owner->school);
        foreach (['40001', '40P01', '55P03'] as $state) {
            foreach (['lock', 'handler'] as $site) {
                $f->fault = [$site, $state, 1];
                $f->prepared = $f->attempts = 0;
                $operation = (string) Str::uuid7();
                $ok = $f->reserve('1', $operation);
                self::assertSame(200, $ok->status, $ok->json());
                self::assertSame([1, 2], [$f->prepared, $f->attempts]);
                $replay = $f->reserve('1', $operation);
                self::assertSame('true', $replay->headers['Edufy-Idempotent-Replay']);
                self::assertSame(CanonicalJson::encode($f->ok($ok)),
                    CanonicalJson::encode($f->ok($replay)));
                self::assertSame(1, $f->prepared);
            }
        }
        $f->fault = ['handler', '40001', 3];
        $f->prepared = $f->attempts = 0;
        $operation = (string) Str::uuid7();
        $failed = $f->reserve('1', $operation);
        self::assertSame(503, $failed->status);
        self::assertSame('unknown', $failed->body['outcome']);
        self::assertSame([1, 3], [$f->prepared, $f->attempts]);
        self::assertFalse(DB::table('bil_wire_commands')->where('operation_id', $operation)->exists());
        self::assertFalse(DB::table('trf_reservations')->where('work_ref', $operation)->exists());

        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }
        $worker = pcntl_fork();
        self::assertNotSame(-1, $worker);
        if ($worker === 0) {
            $f->fault = ['after_prepare', '', 1];
            $f->reserve('1', $operation);
            exit(1);
        }
        pcntl_waitpid($worker, $status);
        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(73, pcntl_wexitstatus($status));
        self::assertFalse(DB::table('bil_wire_commands')->where('operation_id', $operation)->exists());
        self::assertSame(200, $f->reserve('1', $operation)->status);
        self::assertSame(1, DB::table('trf_reservations')->where('work_ref', $operation)->count());
    }
}

/** Real owner commands and an isolated Wire catalog for the four upstream usage participants. */
final class DelegationFixture
{
    public readonly TarifflerP61Fixture $owner;

    public string $root;

    public string $assignment;

    public string $context;

    public AccessQuery $query;

    public array $fault = [];

    public ?string $region = null;

    public ?string $network = null;

    public ?string $staleSchool = null;

    public bool $tutorVerified = true;

    public int $attempts = 0;

    public int $prepared = 0;

    public ?\Closure $onLockTimeout = null;

    private readonly string $from;

    private readonly string $meter;

    private readonly ContractCatalog $catalog;

    private const TOKEN = 'commerce-delegation-fixture-internal-token';

    public function __construct(bool $schoolSpace = false)
    {
        $this->owner = new TarifflerP61Fixture;
        $this->owner->install($schoolSpace);
        $this->from = (new DateTimeImmutable('-1 minute'))->format(DATE_ATOM);
        $this->meter = DB::table('trf_meters')->where(['space_id' => config('tariffler.space_id'), 'meter_key' => 'ai.credits'])->value('id');
        $tutors = new readonly class($this) implements VerifiedAuthorPort
        {
            public function __construct(private DelegationFixture $fixture) {}

            public function isVerifiedAuthorForUser(string $userId): bool
            {
                return $this->fixture->tutorVerified && $userId === $this->fixture->owner->actor;
            }
        };
        $authority = new EdufyAuthorityVerifier($this->ownerClient(...), $tutors, app(EdufyCoverageEvidence::class));
        app()->instance(EdufyAuthorityVerifier::class, $authority);
        app()->instance(AuthorityVerifier::class, new QuotaHierarchyAuthority($authority, $authority, app(EdufyCoverageEvidence::class),
            $tutors, app(TarifflerPoolRefRepository::class)));
        $this->catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        config(['commerce.wire.credentials' => [$this->credential(['commerce.tariffs.manage', 'commerce.quota.delegations.assign',
            'commerce.quota.delegations.sublimit', 'commerce.quota.delegations.transfer'])]]);
        app()->forgetInstance(WireKernel::class);
        app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY);
    }

    private function credential(array $operations): array
    {
        return ['caller' => 'admin', 'sha256' => hash('sha256', self::TOKEN), 'testing' => true, 'operations' => $operations];
    }

    private function send(WireKernel $kernel, string $operation, string $path, array $payload, ?string $id = null, int $revision = 0): WireResponse
    {
        $id ??= (string) Str::uuid7();

        return $kernel->handle('POST', $path, ['authorization' => 'Bearer '.self::TOKEN], json_encode([
            'operation_id' => $id, 'correlation_id' => $id, 'causation_id' => null, 'actor_credential' => 'fixture',
            'expected_revision' => $revision, 'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => substr($operation, 9)],
            'payload' => $payload,
        ], JSON_THROW_ON_ERROR));
    }

    public function ok(WireResponse $response): array
    {
        Assert::assertSame(200, $response->status, $response->json());

        return json_decode($response->json(), true, flags: JSON_THROW_ON_ERROR)['data']['result'];
    }

    public function command(string $verb, array $payload, int $revision = 0): WireResponse
    {
        $id = 'commerce.quota.delegations.'.$verb;

        return $this->send(app(WireKernel::class), $id, $this->catalog->operation($id)->path, $payload + ['owner_ref' => $this->root,
            'assignment_id' => $this->assignment, 'service_context' => $this->context, 'effective_at' => $this->from], revision: $revision);
    }

    public function assignRoot(string $ref, string $family): void
    {
        $this->root = $ref;
        $this->context = str_starts_with($ref, 'parent:') ? 'home_homework' : 'school_lesson';
        $version = DB::table('trf_plan_versions as v')->join('trf_plans as p', 'v.plan_id', '=', 'p.id')
            ->where(['p.space_id' => config('tariffler.space_id'), 'p.family_key' => $family, 'v.version' => 1])->value('v.id');
        $id = 'commerce.tariffs.manage';
        $this->assignment = $this->ok($this->send(app(WireKernel::class), $id, $this->catalog->operation($id)->path, [
            'action' => 'assign', 'subject_ref' => $ref, 'service_context' => $this->context,
            'plan_version_id' => $version, 'effective_from' => $this->from,
        ]))['id'];
        [$type, $subject] = explode(':', $ref);
        $basis = new Ref('edufy', $type, $subject);
        DB::table('trf_stream_windows')->insert(['space_id' => config('tariffler.space_id'), 'id' => (string) Str::uuid7(),
            'export_partition' => $this->assignment, 'period_ref' => $this->assignment, 'starts_at' => $this->from,
            'ends_at' => (new DateTimeImmutable('+1 day'))->format(DATE_ATOM), 'basis_refs' => CanonicalJson::encode([$basis])]);
    }

    public function ministry(string $quantity): string
    {
        $this->assignRoot('ministry:'.$this->owner->ministry, 'b2g_ministry');
        $id = $this->ok($this->command('assign', ['action' => 'ministry_year', 'quantity_minor' => $quantity]))['id'];
        Assert::assertSame(12, DB::table('bil_tariffler_grant_receipts')->where('pool_uuid', $id)->count());

        return $id;
    }

    public function edgePayload(string $from, string $to, string $limit, ?string $school = null, bool $spillover = false, string $cadence = 'monthly'): array
    {
        $p = ['action' => 'shared_sublimit', 'from_ref' => $from, 'beneficiary_ref' => $to, 'limit_minor' => $limit, 'cadence' => $cadence];
        if (str_starts_with($this->root, 'ministry:')) {
            $p += ['school_id' => $school ?? $this->owner->school, 'spillover' => $spillover];
        }

        return $p;
    }

    public function edge(string $from, string $to, string $limit, ?string $school = null, bool $spillover = false, string $cadence = 'monthly'): string
    {
        return $this->ok($this->command('assign', $this->edgePayload($from, $to, $limit, $school, $spillover, $cadence)))['id'];
    }

    public function useSchool(string $school): void
    {
        $this->query = $this->owner->query('school_lesson', 'school', $school);
    }

    public function verifiedProfile(): void
    {
        $id = (string) Str::uuid7();
        $db = DB::connection('pgsql');
        OwnerRuntimeFixture::seedIdentityUser($db, $this->owner->actor, 'Verifier', $this->owner->actor.'@example.test');
        DB::connection('commerce')->table('bil_legal_entities')->insert(['id' => $id, 'owner_type' => 'school', 'owner_id' => $this->owner->school,
            'entity_kind' => 'state_budget_institution', 'legal_name' => 'P6.2 school', 'inn' => '7701234567', 'kpp' => '770101001',
            'tax_regime' => 'osno', 'status' => 'verified', 'verified_by' => $this->owner->actor, 'verified_at' => now()]);
        $db->table('commerce.bil_billing_profiles')->insert(['id' => (string) Str::uuid7(), 'legal_entity_id' => $id,
            'billium_account_ref' => 'school:'.$this->owner->school, 'contact_email' => 'p62@example.test']);
    }

    public function remaining(string $pool): string
    {
        return app(GrantLedger::class)->remaining(config('tariffler.space_id'), $pool, new DateTimeImmutable)['available'];
    }

    public function usageCatalog(): ContractCatalog
    {
        // These SPI exercises have no public v2 wire contracts until P6.3.
        $dir = storage_path('framework/testing/p62-wire');
        if (! is_dir($dir.'/commerce/http/v1')) {
            mkdir($dir.'/commerce/http/v1', 0777, true);
            symlink($this->catalog->contractsDir.'/_shared', $dir.'/_shared');
            $ops = [];
            foreach (['reserve', 'dispatch', 'settle', 'correct', 'record'] as $name) {
                $ops[] = ['id' => 'commerce.fixture.'.$name, 'method' => 'POST', 'path' => '/fixture/'.$name,
                    'kind' => 'command', 'timeout_class' => 'sensitive', 'idempotency_retention_days' => 30,
                    'request' => 'request.json', 'responses' => [200 => 'response.json'], 'implemented_in' => 'test'];
            }
            $base = $dir.'/commerce/http/v1/';
            foreach (['request' => 'command', 'response' => 'success'] as $name => $schema) {
                file_put_contents($base.$name.'.json', json_encode(['$ref' => 'https://contracts.edufy.internal/_shared/'.$schema.'.schema.json']));
            }
            file_put_contents($base.'operations.json', json_encode(['owner' => 'commerce', 'operations' => $ops]));
        }

        return new ContractCatalog($dir);
    }

    private function failAt(string $site): void
    {
        if (($this->fault[0] ?? null) !== $site || $this->fault[2] === 0) {
            return;
        }
        $this->fault[2]--;
        if ($site === 'after_prepare') {
            exit(73);
        }
        $state = $this->fault[1];
        Assert::assertContains($state, ['40001', '40P01', '55P03']);
        $sql = "DO \$\$ BEGIN RAISE EXCEPTION 'injected conflict' USING ERRCODE = '$state'; END \$\$";
        if ($site === 'lock') {
            DB::connection()->getPdo()->exec($sql);
        } else {
            DB::statement($sql);
        }
    }

    private function usage(string $verb, array $payload, callable $bind, ?string $operation = null): WireResponse
    {
        $catalog = $this->usageCatalog();
        $op = 'commerce.fixture.'.$verb;
        $handlers = new HandlerRegistry($catalog, 'commerce');
        $registry = new RetryableAtomicIdempotencyRegistry(new PostgresIdempotencyRegistry(
            function (string $sql, array $args): array {
                if (str_contains($sql, 'pg_advisory_xact_lock')) {
                    $this->attempts++;
                    $this->failAt('lock');
                    if ($this->onLockTimeout !== null) {
                        DB::statement("SET LOCAL lock_timeout = '25ms'");
                        try {
                            return DB::connection()->select($sql, $args, false);
                        } catch (\PDOException $e) {
                            Assert::assertSame('55P03', $e->errorInfo[0]);
                            ($this->onLockTimeout)();
                            $this->onLockTimeout = null;
                            throw $e;
                        }
                    }
                }

                return DB::connection()->select($sql, $args, false);
            }, fn () => DB::transactionLevel() > 0, fn ($run) => DB::transaction($run),
            'bil_wire_commands', 'commerce', failFastOnContention: false));
        $bind($handlers, $op, $registry);
        $kernel = new WireKernel($catalog, 'commerce', new CredentialStore('commerce', [$this->credential([$op])], false), $handlers, $registry);

        return $this->send($kernel, $op, '/fixture/'.$verb, $payload, $operation);
    }

    public function reserve(string $maximum, ?string $id = null): WireResponse
    {
        $query = $this->query;

        return $this->usage('reserve', ['maximum' => $maximum, 'meter' => $this->meter, 'query' => ReserveUsage::input($query, $this->meter, $maximum)],
            function ($handlers, $op, $registry) use ($query): void {
                $h = new CommerceWireReserveHandler(app(PreparedTarifflerReservePort::class), $registry, static function () {
                    $db = DB::connection();
                    if (! $db instanceof PostgresConnection) {
                        throw new \LogicException('Reservation requires PostgreSQL');
                    }

                    return $db;
                },
                    fn () => $query, fn ($r) => $this->identity(ReserveUsage::ACTION, $r->operationId, ReserveUsage::input($query, $r->payload['meter'], $r->payload['maximum'])),
                    fn ($r) => $r->payload['meter'], fn ($r) => $r->payload['maximum'], function ($receipt) {
                        $this->failAt('handler');
                        if ($receipt->command->resultCode !== CommandResultCode::Succeeded) {
                            throw new WireException(ErrorCode::Conflict, [['reason' => $receipt->reason ?? 'reserve_rejected']]);
                        }

                        return new HandlerResult(['result' => ['id' => $receipt->reservationId, 'version' => $receipt->stateVersion,
                            'fence' => $receipt->fence]]);
                    });
                $handlers->bind($op, $h->handle(...), fn () => $query->actor->key(), function ($r, $hash, $binding) use ($h) {
                    $this->prepared++;
                    $h->prepare($r, $hash, $binding);
                    $this->failAt('after_prepare');
                    if ($this->staleSchool !== null) {
                        $school = new Ref('edufy', 'school', $this->staleSchool);
                        app(AuthorityRevocationConsumer::class)->project(config('tariffler.space_id'),
                            AuthorityRevocationConsumer::authority('billing_profile'), $school, $school,
                            $this->owner->revision, true, 'stale-school:'.$r->operationId);
                    }
                });
            }, $id);
    }

    private function identity(string $action, string $operation, array $input): CommandIdentity
    {
        return CommandIdentity::fromPayload($this->query->space, new Ref('edufy', 'service', 'ai'), $action, $operation, $input);
    }

    private function effect(string $verb, string $action, array $input, callable $prepare, callable $execute): WireResponse
    {
        return $this->usage($verb, $input, function ($handlers, $op) use ($action, $input, $prepare, $execute) {
            CommerceWireReserveHandler::bindParticipant($handlers, $op, fn () => $this->query->actor->key(), fn () => DB::connection(),
                function ($r) use ($action, $input, $prepare) {
                    $id = $this->identity($action, $r->operationId, $input);

                    return app(EdufyAuthorityVerifier::class)->forCommand($id, fn () => $prepare($id));
                }, function ($db, $plan) use ($execute) {
                    $result = $execute($db, $plan);
                    if ($result->command->resultCode !== CommandResultCode::Succeeded) {
                        throw new WireException(ErrorCode::Conflict, [['reason' => $result->reason ?? 'rejected']]);
                    }

                    return new HandlerResult(['result' => $result->command->resultBody]);
                });
        });
    }

    public function spend(string $maximum, string $actual): array
    {
        $work = (string) Str::uuid7();
        $r = $this->ok($this->reserve($maximum, $work));
        $dispatch = app(DispatchReservation::class);
        $args = [$this->query, $r['id'], $r['version'], $r['fence'], 'attempt-one'];
        $this->ok($this->effect('dispatch', DispatchReservation::AUTHORIZE, DispatchReservation::input(...$args),
            fn ($id) => $dispatch->prepareDispatch($id, $this->query, DispatchReservation::AUTHORIZE, ...array_slice($args, 1)), $dispatch->executePreparedDispatch(...)));
        $now = new DateTimeImmutable;
        $fact = new UsageFact(new Ref('edufy', 'service', 'ai'), (string) Str::uuid7(), 'attempt-one', $this->meter, 'credit', $actual,
            $now->modify('-1 second'), $now, new Ref('edufy', 'usage', $work), workRef: $work);
        $settle = app(SettleUsage::class);
        $args = [$this->query, $r['id'], $fact];
        $result = $this->ok($this->effect('settle', SettleUsage::SETTLE, SettleUsage::settleInput(...$args),
            fn ($id) => $settle->prepareSettle($id, ...$args), $settle->executePreparedSettle(...)));
        Assert::assertSame($actual, $result['included']);

        return [$fact, $result['digest']];
    }

    public function correct(array $original, string $quantity): void
    {
        [$fact, $digest] = $original;
        $replacement = new UsageFact($fact->source, $fact->factId, $fact->attempt, $fact->meter, $fact->unit,
            $quantity, $fact->from, $fact->until, $fact->evidence, workRef: $fact->workRef, revision: 2, predecessorDigest: $digest);
        $correct = app(CorrectUsage::class);
        $args = [$this->query, $replacement, new Ref('edufy', 'reason', 'provider_actual')];
        $this->ok($this->effect('correct', CorrectUsage::ACTION, CorrectUsage::input(...$args),
            fn ($id) => $correct->prepareCorrection($id, ...$args), $correct->executePreparedCorrection(...)));
    }

    public function recordWithoutReservation(): WireResponse
    {
        $now = new DateTimeImmutable;
        $fact = new UsageFact(new Ref('edufy', 'service', 'ai'), (string) Str::uuid7(), null, $this->meter, 'credit', '1',
            $now->modify('-1 second'), $now, new Ref('edufy', 'test', 'record'));
        $basis = new PreapprovedBasis((string) Str::uuid7(), '0', false, true);
        $settle = app(SettleUsage::class);
        $args = [$this->query, $basis, $fact];

        return $this->effect('record', SettleUsage::RECORD, SettleUsage::recordInput(...$args),
            fn ($id) => $settle->prepareRecord($id, ...$args), $settle->executePreparedRecord(...));
    }

    private function ownerClient(string $owner): WireClient
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $client = new Client(['handler' => function (RequestInterface $request) {
            Assert::assertSame(0, DB::transactionLevel());
            $call = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $path = $request->getUri()->getPath();
            $id = $this->owner->actor;
            $school = $call['payload']['school_id'] ?? $this->owner->school;
            $result = match ($path) {
                '/internal/v1/principals/validate' => ['account_id' => $id, 'session_revision' => 1, 'principal_revision' => 1,
                    'expires_at' => (new DateTimeImmutable('+10 minutes'))->format(DATE_ATOM)],
                '/internal/v1/principal/resolve' => ['accounts' => [[
                    'account_id' => $id, 'exists' => true, 'canonical_id' => $id, 'history_ids' => [],
                    'status' => $this->owner->active ? 'active' : 'suspended', 'writable' => $this->owner->active,
                    'platform_administrator' => true, 'notifiable' => true, 'age' => ['years' => 27, 'minor' => false, 'band' => 'adult'],
                ]]],
                '/internal/v1/guardianship/read' => ['links' => [['parent_id' => $id, 'student_id' => $this->owner->student]]],
                '/internal/v1/actor-context/resolve' => ['actor_id' => $id, 'memberships' => [[
                    'school_id' => $school, 'student' => false, 'parent' => false, 'staff' => true, 'staff_verified' => true,
                    'positions' => [], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
                ]], 'roles' => [['permission' => 'app.ai.lesson.use', 'role' => $this->owner->role]], 'decision_version' => 'v1:'.str_repeat('a', 64)],
                '/internal/v1/enrollment/verify' => ['students' => [['student_id' => $this->owner->student, 'enrolled' => $this->owner->enrolled, 'class_ids' => []]]],
                '/internal/v1/billing-profile/read' => ['school_id' => $school,
                    'billing_classification_status' => $this->owner->classified ? 'classified' : 'pending_classification',
                    'ownership_kind' => $this->owner->delegated ? 'public_regional' : 'private',
                    'billing_mode' => $this->owner->delegated ? 'delegated_plus_topup' : 'self_pay',
                    'billing_profile_revision' => $this->owner->revision, 'billing_profile_classified_at' => '2026-11-30T00:00:00Z',
                    'is_active' => true, 'ministry_id' => $this->owner->delegated ? $this->owner->ministry : null, 'region_id' => $this->region, 'network_id' => $this->network],
                '/internal/v1/jurisdictions/read' => ['authority_id' => $this->owner->ministry, 'revision' => $this->owner->revision],
                default => throw new \LogicException('Unexpected owner path '.$path),
            };

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $call['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
            ], JSON_THROW_ON_ERROR)));
        }]);

        return new WireClient($catalog, new OwnerEndpoint('commerce', $owner, 'https://owner.test', str_repeat('x', 32)), http: $client);
    }
}
