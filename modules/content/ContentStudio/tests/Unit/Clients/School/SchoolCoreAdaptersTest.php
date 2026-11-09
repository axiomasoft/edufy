<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit\Clients\School;

use Composer\Autoload\ClassLoader;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Infrastructure\Clients\School\HttpClassDirectory;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use ReflectionClass;

/** Component transport and mapping evidence against the contract double, not owner integration. */
final class SchoolCoreAdaptersTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const string CLASS_ID = '01920000-0000-7000-8000-000000000002';

    private const string OTHER = '01920000-0000-7000-8000-000000000003';

    private ContractCatalog $catalog;

    private DoubleServer $double;

    private TenantContext $tenant;

    private array $history = [];

    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CONTENT_SCHOOL_URL', 'CONTENT_SCHOOL_CREDENTIAL'] as $name) {
            $this->originalEnvironment[$name] = getenv($name);
            putenv($name);
        }
        $this->catalog = new ContractCatalog(dirname(__DIR__, 7).'/contracts');
        $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($this->catalog->contractsDir, 'school', 'content',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/content-school-'.bin2hex(random_bytes(4)), $autoload))->start();
        $this->tenant = app(TenantContext::class);
    }

    protected function tearDown(): void
    {
        $this->double->stop();
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function test_maps_exact_class_in_current_school_with_scoped_fresh_requests(): void
    {
        $reader = $this->reader();
        $this->plan([$this->classRow()]);
        $this->inSchool(function () use ($reader): void {
            self::assertSame(self::SCHOOL, $reader->schoolIdOfClass(self::CLASS_ID));
            self::assertSame(self::SCHOOL, $reader->schoolIdOfClass(self::CLASS_ID));
        });
        self::assertCount(2, $this->history);
        $bodies = [];
        foreach ($this->history as $call) {
            $request = $call['request'];
            self::assertSame('/internal/v1/structure/read', $request->getUri()->getPath());
            self::assertSame('POST', $request->getMethod());
            self::assertSame($this->double->endpoint()->authorization(), $request->getHeaderLine('Authorization'));
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['school_id' => self::SCHOOL, 'class_ids' => [self::CLASS_ID], 'include' => ['classes']], $body['payload']);
            self::assertSame(['type' => 'school', 'owner' => 'school', 'id' => self::SCHOOL, 'purpose' => 'structure.read'], $body['scope']);
            self::assertNull($body['actor_credential']);
            $bodies[] = $body;
        }
        self::assertNotSame($bodies[0]['operation_id'], $bodies[1]['operation_id']);
        self::assertNotSame($bodies[0]['correlation_id'], $bodies[1]['correlation_id']);
    }

    public function test_empty_owner_result_is_absence_and_previous_success_is_not_cached(): void
    {
        $reader = $this->reader();
        $this->inSchool(function () use ($reader): void {
            $this->plan([$this->classRow()]);
            self::assertSame(self::SCHOOL, $reader->schoolIdOfClass(self::CLASS_ID));
            $this->plan([]);
            self::assertNull($reader->schoolIdOfClass(self::CLASS_ID));
        });
        self::assertCount(2, $this->history);
    }

    public function test_inactive_or_historical_class_still_identifies_its_school(): void
    {
        $row = $this->classRow();
        $row['is_active'] = false;
        $row['year_is_current'] = false;
        $this->plan([$row]);
        $this->inSchool(fn () => self::assertSame(self::SCHOOL, $this->reader()->schoolIdOfClass(self::CLASS_ID)));
    }

    public function test_each_call_uses_the_current_school_instead_of_remembering_a_previous_tenant(): void
    {
        $reader = $this->reader();
        $this->plan([$this->classRow()]);
        $this->inSchool(fn () => self::assertSame(self::SCHOOL, $reader->schoolIdOfClass(self::CLASS_ID)));
        $row = $this->classRow();
        $row['school_id'] = self::OTHER;
        $this->plan([$row]);
        $this->tenant->runFor(new TenantKey('school', self::OTHER),
            fn () => self::assertSame(self::OTHER, $reader->schoolIdOfClass(self::CLASS_ID)));
        self::assertCount(2, $this->history);
        $body = json_decode((string) $this->history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::OTHER, $body['payload']['school_id']);
        self::assertSame(self::OTHER, $body['scope']['id']);
    }

    public function test_rejects_foreign_identity_and_extra_or_duplicate_rows(): void
    {
        $reader = $this->reader();
        $foreignClass = $this->classRow();
        $foreignClass['id'] = self::OTHER;
        $foreignSchool = $this->classRow();
        $foreignSchool['school_id'] = self::OTHER;
        foreach ([[$foreignClass], [$foreignSchool], [$this->classRow(), $foreignClass], [$this->classRow(), $this->classRow()]] as $rows) {
            $this->plan($rows);
            $this->inSchool(fn () => $this->unavailable(fn () => $reader->schoolIdOfClass(self::CLASS_ID)));
        }
        self::assertCount(4, $this->history);
    }

    public function test_owner_errors_and_timeout_fail_closed_without_retry(): void
    {
        $reader = $this->reader();
        foreach (['reject', 'not_found', 'unavailable', 'stale', 'timeout'] as $scenario) {
            $this->double->plan([HttpClassDirectory::OPERATION => ['scenario' => $scenario, 'delay_ms' => 1000]]);
            $this->inSchool(fn () => $this->unavailable(fn () => $reader->schoolIdOfClass(self::CLASS_ID)));
        }
        self::assertCount(5, $this->history);
    }

    public function test_pending_and_malformed_owner_replies_are_unavailable(): void
    {
        $result = ['school' => null, 'classes' => [$this->classRow()], 'academic_year' => null, 'max_active_grade' => null];
        foreach ([['status' => 'pending', 'result' => $result], ['status' => 'done', 'result' => ['classes' => []]],
            ['status' => 'done', 'result' => array_replace($result, ['classes' => [['id' => self::CLASS_ID]]])]] as $case) {
            $mock = new MockHandler([function ($request) use ($case): Response {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'], 'status' => $case['status'], 'revision' => null,
                    'data' => ['result' => $case['result']],
                ], JSON_THROW_ON_ERROR));
            }]);
            $client = new WireClient($this->catalog, $this->double->endpoint(), http: new Client(['handler' => HandlerStack::create($mock)]));
            $this->inSchool(fn () => $this->unavailable(fn () => (new HttpClassDirectory($client, $this->tenant))->schoolIdOfClass(self::CLASS_ID)));
            self::assertCount(0, $mock);
        }
    }

    public function test_platform_and_other_tenant_types_cannot_trigger_global_lookup(): void
    {
        $reader = $this->reader();
        foreach ([TenantKey::platform(), new TenantKey('club', self::SCHOOL), new TenantKey('ministry', self::SCHOOL), new TenantKey('person', self::SCHOOL)] as $key) {
            $this->tenant->runFor($key, function () use ($reader): void {
                try {
                    $reader->schoolIdOfClass(self::CLASS_ID);
                    self::fail('A school context is required.');
                } catch (LogicException $error) {
                    self::assertSame('Class directory reads require the current school scope.', $error->getMessage());
                }
            });
        }
        self::assertSame([], $this->history);
    }

    public function test_invalid_class_id_is_denied_before_http(): void
    {
        $reader = $this->reader();
        $this->inSchool(fn () => $this->unavailable(fn () => $reader->schoolIdOfClass('invalid')));
        self::assertSame([], $this->history);
    }

    public function test_missing_tenant_cannot_trigger_global_lookup(): void
    {
        $this->tenant->clear();
        $reader = $this->reader();
        try {
            $reader->schoolIdOfClass(self::CLASS_ID);
            self::fail('A missing tenant must be denied.');
        } catch (LogicException $error) {
            self::assertSame('Школьный или платформенный контекст должен быть задан явно.', $error->getMessage());
        }
        self::assertSame([], $this->history);
    }

    public function test_transaction_guard_prevents_foreign_io(): void
    {
        DB::partialMock()->shouldReceive('transactionLevel')->once()->andReturn(1);
        $reader = $this->reader();
        $this->inSchool(function () use ($reader): void {
            try {
                $reader->schoolIdOfClass(self::CLASS_ID);
                self::fail('Foreign IO inside a transaction is forbidden.');
            } catch (LogicException $error) {
                self::assertSame('Class directory IO requires no caller transaction.', $error->getMessage());
            }
        });
        self::assertSame([], $this->history);
    }

    public function test_provider_binds_configured_adapter_and_missing_configuration_fails_closed(): void
    {
        // Resolving publication services without School configuration must remain possible for non-class scopes.
        self::assertInstanceOf(HttpClassDirectory::class, app(ClassDirectory::class));
        $this->inSchool(fn () => $this->unavailable(fn () => app(ClassDirectory::class)->schoolIdOfClass(self::CLASS_ID)));
        $endpoint = $this->double->endpoint();
        putenv('CONTENT_SCHOOL_URL='.$endpoint->baseUrl);
        // Use a real double's credential without exposing it to an artifact.
        putenv('CONTENT_SCHOOL_CREDENTIAL='.substr($endpoint->authorization(), strlen('Bearer ')));
        self::assertInstanceOf(HttpClassDirectory::class, app(ClassDirectory::class));
        $this->plan([$this->classRow()]);
        $this->inSchool(fn () => self::assertSame(self::SCHOOL, app(ClassDirectory::class)->schoolIdOfClass(self::CLASS_ID)));
    }

    private function reader(): HttpClassDirectory
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($this->history));

        return new HttpClassDirectory(new WireClient($this->catalog, $this->double->endpoint(),
            ['connect' => 0.2, 'default' => 0.5], new Client(['handler' => $stack])), $this->tenant);
    }

    private function inSchool(callable $operation): mixed
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL), $operation);
    }

    private function classRow(): array
    {
        return ['id' => self::CLASS_ID, 'school_id' => self::SCHOOL, 'academic_year_id' => self::OTHER,
            'grade' => 5, 'is_active' => true, 'year_is_current' => true];
    }

    private function plan(array $classes): void
    {
        $this->double->plan([HttpClassDirectory::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'school' => null, 'classes' => $classes, 'academic_year' => null, 'max_active_grade' => null,
        ]]]]);
    }

    private function unavailable(callable $operation): void
    {
        try {
            $operation();
            self::fail('An incomplete or failed owner read must be unavailable.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('school', $error->getMessage());
        }
    }
}
