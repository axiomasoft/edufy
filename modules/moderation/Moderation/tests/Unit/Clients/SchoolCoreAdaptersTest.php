<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit\Clients;

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Infrastructure\Clients\School\HttpSchoolPermissionReader;
use Moderation\Infrastructure\Clients\School\HttpSchoolStaffDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/** Actual adapters -> WireClient -> School contract double; component evidence, not owner integration. */
final class SchoolCoreAdaptersTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-0000000006a1';

    private const ACTOR = '01920000-0000-7000-8000-0000000006b1';

    private const OTHER = '01920000-0000-7000-8000-0000000006c1';

    private const PERMISSION = 'app.contingent.vetting.review';

    private DoubleServer $double;

    private TenantContextResolver $tenant;

    private HttpSchoolPermissionReader $permissions;

    private HttpSchoolStaffDirectory $staff;

    private array $history = [];

    private mixed $previousDatabase;

    private object $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDatabase = DB::getFacadeRoot();
        // Component fixture only; real transaction refusal is exercised on PG16.
        $this->database = new class
        {
            public int $level = 0;

            public function transactionLevel(): int
            {
                return $this->level;
            }
        };
        DB::swap($this->database);
        for ($dir = __DIR__; ! is_dir($dir.'/contracts/_shared'); $dir = dirname($dir)) {
            if ($dir === dirname($dir)) {
                throw new RuntimeException('contracts not found');
            }
        }
        $catalog = new ContractCatalog($dir.'/contracts');
        $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'moderation',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/moderation-core-'.bin2hex(random_bytes(4)), $autoload))->start();
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($this->history));
        $client = new WireClient($catalog, $this->double->endpoint(), ['connect' => 0.1, 'default' => 0.3], new Client(['handler' => $stack]));
        $this->tenant = new TenantContextResolver;
        $this->permissions = new HttpSchoolPermissionReader($client, $this->tenant);
        $this->staff = new HttpSchoolStaffDirectory($client, $this->tenant);
    }

    protected function tearDown(): void
    {
        $this->double->stop();
        if ($this->previousDatabase === null) {
            DB::clearResolvedInstance('db');
        } else {
            DB::swap($this->previousDatabase);
        }
        parent::tearDown();
    }

    #[DataProvider('ports')]
    public function test_transactions_refuse_owner_io_before_any_http_request(string $port): void
    {
        $this->answer($port, $this->facts($port));
        foreach ([1, 2] as $level) {
            $this->database->level = $level;
            try {
                $this->read($port);
                self::fail('Expected owner IO to refuse the transaction');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('school', $error->owner);
                self::assertSame('owner_io_requires_no_transaction', $error->reason);
            }
        }
        self::assertSame([], $this->history);
        $this->database->level = 0;
        $this->read($port);
        self::assertCount(1, $this->history);
    }

    public function test_permission_role_keeps_the_actual_grant_and_explicit_null_denial_without_caching(): void
    {
        $facts = $this->facts('role');
        $this->answer('role', $facts);
        self::assertSame('school_director', $this->read('role'));
        $facts['roles'][0]['role'] = null;
        $facts['decision_version'] = 'v1:next';
        $this->answer('role', $facts);
        self::assertNull($this->read('role'));
        self::assertCount(2, $this->history);
        foreach ($this->history as $exchange) {
            $body = $this->body($exchange);
            self::assertSame('/internal/v1/actor-context/resolve', $exchange['request']->getUri()->getPath());
            self::assertSame($this->scope('actor_context.resolve'), $body['scope']);
            self::assertSame(['actor_id' => self::ACTOR, 'school_id' => self::SCHOOL, 'permissions' => [self::PERMISSION],
                'purpose' => 'school_permission_reader.role_for'], $body['payload']);
        }
    }

    public function test_permission_holders_require_the_exact_selector_and_return_a_fresh_complete_empty_audience(): void
    {
        $this->answer('audience', ['actor_ids' => [self::ACTOR, self::OTHER], 'complete' => true]);
        self::assertSame([self::ACTOR, self::OTHER], $this->read('audience'));
        $this->answer('audience', ['actor_ids' => [], 'complete' => true]);
        self::assertSame([], $this->read('audience'));
        self::assertCount(2, $this->history);
        foreach ($this->history as $exchange) {
            $body = $this->body($exchange);
            self::assertSame('/internal/v1/audience/resolve', $exchange['request']->getUri()->getPath());
            self::assertSame($this->scope('audience.resolve'), $body['scope']);
            self::assertSame(['school_id' => self::SCHOOL, 'selector' => 'permission_holders', 'permission' => self::PERMISSION], $body['payload']);
        }
    }

    public function test_staff_uses_the_requested_actor_school_fact_without_requiring_verification(): void
    {
        $facts = $this->facts('staff');
        $this->answer('staff', $facts);
        self::assertTrue($this->read('staff'));
        $facts['memberships'][0]['staff'] = false;
        $facts['memberships'][0]['positions'] = [];
        $facts['memberships'][0]['parent'] = true;
        $facts['decision_version'] = 'v1:parent';
        $this->answer('staff', $facts);
        self::assertFalse($this->read('staff'));
        $facts['memberships'] = [];
        $facts['decision_version'] = 'v1:none';
        $this->answer('staff', $facts);
        self::assertFalse($this->read('staff'));
        self::assertCount(3, $this->history);
        foreach ($this->history as $exchange) {
            $body = $this->body($exchange);
            self::assertSame('/internal/v1/actor-context/resolve', $exchange['request']->getUri()->getPath());
            self::assertSame($this->scope('actor_context.resolve'), $body['scope']);
            self::assertSame(['actor_id' => self::ACTOR, 'school_id' => self::SCHOOL, 'permissions' => [],
                'purpose' => 'school_staff_directory.is_staff'], $body['payload']);
        }
    }

    #[DataProvider('actorFailures')]
    public function test_foreign_duplicate_or_malformed_actor_facts_fail_closed(string $port, string $invalid): void
    {
        $facts = $this->facts($port);
        switch ($invalid) {
            case 'actor': $facts['actor_id'] = self::OTHER;
                break;
            case 'school': $facts['memberships'][0]['school_id'] = self::OTHER;
                break;
            case 'duplicate school': $facts['memberships'][] = $facts['memberships'][0];
                break;
            case 'version': $facts['decision_version'] = '';
                break;
            case 'staff type': $facts['memberships'][0]['staff'] = 'yes';
                break;
            case 'missing staff': unset($facts['memberships'][0]['staff']);
                break;
        }
        $this->answer($port, $facts);
        $this->unavailable($port);
        self::assertCount(1, $this->history);
    }

    public static function actorFailures(): iterable
    {
        foreach (['role', 'staff'] as $port) {
            foreach (['actor', 'school', 'duplicate school', 'version', 'staff type', 'missing staff'] as $invalid) {
                yield "$port $invalid" => [$port, $invalid];
            }
        }
    }

    #[DataProvider('roleFailures')]
    public function test_missing_ambiguous_or_unrequested_roles_do_not_become_authority(string $invalid): void
    {
        $facts = $this->facts('role');
        $facts['roles'] = match ($invalid) {
            'missing' => [],
            'unrequested' => [['permission' => 'other.permission', 'role' => 'school_admin']],
            'duplicate' => [$facts['roles'][0], $facts['roles'][0]],
            'empty role' => [['permission' => self::PERMISSION, 'role' => '']],
            'missing role' => [['permission' => self::PERMISSION]],
        };
        $this->answer('role', $facts);
        $this->unavailable('role');
        self::assertCount(1, $this->history);
    }

    public static function roleFailures(): iterable
    {
        foreach (['missing', 'unrequested', 'duplicate', 'empty role', 'missing role'] as $invalid) {
            yield $invalid => [$invalid];
        }
    }

    #[DataProvider('audienceFailures')]
    public function test_partial_or_malformed_audiences_never_become_recipient_lists(array $facts): void
    {
        $this->answer('audience', $facts);
        $this->unavailable('audience');
        self::assertCount(1, $this->history);
    }

    public static function audienceFailures(): iterable
    {
        yield 'incomplete' => [['actor_ids' => [self::ACTOR], 'complete' => false]];
        yield 'missing completeness' => [['actor_ids' => [self::ACTOR]]];
        yield 'invalid identity' => [['actor_ids' => ['not-a-uuid'], 'complete' => true]];
        yield 'missing identities' => [['complete' => true]];
    }

    #[DataProvider('ports')]
    public function test_platform_and_other_tenants_are_refused_before_http(string $port): void
    {
        foreach ([TenantKey::platform(), new TenantKey('person', self::ACTOR), new TenantKey('club', self::OTHER)] as $key) {
            try {
                $this->tenant->runFor($key, fn () => $this->invoke($port));
                self::fail('Expected an explicit school requirement');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('school', $error->owner);
                self::assertSame('explicit_school_required', $error->reason);
            }
        }
        self::assertSame([], $this->history);
        $this->expectException(LogicException::class);
        $this->invoke($port);
    }

    #[DataProvider('ports')]
    public function test_each_read_uses_the_current_tenant_instead_of_reusing_another_schools_answer(string $port): void
    {
        $this->answer($port, $this->facts($port));
        $this->read($port);
        $facts = $this->facts($port);
        if ($port !== 'audience') {
            $facts['memberships'][0]['school_id'] = self::OTHER;
        }
        $this->answer($port, $facts);
        $this->tenant->runFor(new TenantKey('school', self::OTHER), fn () => $this->invoke($port));
        self::assertCount(2, $this->history);
        $body = $this->body($this->history[1]);
        self::assertSame(self::OTHER, $body['scope']['id']);
        self::assertSame(self::OTHER, $body['payload']['school_id']);
    }

    #[DataProvider('ownerFailures')]
    public function test_owner_failures_after_success_do_not_reuse_stale_facts_or_retry(string $port, string $scenario): void
    {
        $this->answer($port, $this->facts($port));
        $this->read($port);
        $this->double->plan([$this->operation($port) => ['scenario' => $scenario, 'delay_ms' => 900]]);
        $this->unavailable($port);
        self::assertCount(2, $this->history);
    }

    public static function ownerFailures(): iterable
    {
        foreach (self::ports() as [$port]) {
            foreach (['unavailable', 'reject', 'not_found', 'timeout'] as $scenario) {
                yield "$port $scenario" => [$port, $scenario];
            }
        }
    }

    #[DataProvider('ports')]
    public function test_connection_loss_after_success_fails_closed_without_retry(string $port): void
    {
        $this->answer($port, $this->facts($port));
        $this->read($port);
        $this->double->stop();
        $this->unavailable($port);
        self::assertCount(2, $this->history);
    }

    public static function ports(): iterable
    {
        yield 'role' => ['role'];
        yield 'audience' => ['audience'];
        yield 'staff' => ['staff'];
    }

    private function read(string $port): mixed
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => $this->invoke($port));
    }

    private function invoke(string $port): mixed
    {
        return match ($port) {
            'role' => $this->permissions->roleFor(self::ACTOR, self::PERMISSION),
            'audience' => $this->permissions->actorIdsFor(self::PERMISSION),
            'staff' => $this->staff->isStaff(self::ACTOR),
        };
    }

    private function unavailable(string $port): void
    {
        try {
            $this->read($port);
            self::fail('Expected CapabilityUnavailable');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school', $error->owner);
        }
    }

    private function answer(string $port, array $facts): void
    {
        $this->double->plan([$this->operation($port) => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    }

    private function operation(string $port): string
    {
        return $port === 'audience' ? 'school.audience.resolve' : 'school.actor_context.resolve';
    }

    private function facts(string $port): array
    {
        if ($port === 'audience') {
            return ['actor_ids' => [self::ACTOR], 'complete' => true];
        }

        return ['actor_id' => self::ACTOR, 'memberships' => [[
            'school_id' => self::SCHOOL, 'student' => false, 'parent' => false, 'staff' => true, 'staff_verified' => false,
            'positions' => ['director'], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
        ]], 'roles' => $port === 'role' ? [['permission' => self::PERMISSION, 'role' => 'school_director']] : [], 'decision_version' => 'v1:first'];
    }

    private function scope(string $purpose): array
    {
        return ['type' => 'school', 'owner' => 'school', 'id' => self::SCHOOL, 'purpose' => $purpose];
    }

    private function body(array $exchange): array
    {
        return json_decode((string) $exchange['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
