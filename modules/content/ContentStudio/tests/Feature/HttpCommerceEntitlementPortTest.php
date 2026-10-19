<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use Composer\Autoload\ClassLoader;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Infrastructure\Clients\Commerce\HttpEntitlementPort;
use ContentStudio\Infrastructure\Unavailable\CommerceEntitlementPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Edufy\Wire\WireConfigurationError;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** Named Commerce DoubleServer proves consumer transport only; it supplies no real financial or human authority. */
final class HttpCommerceEntitlementPortTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-000000000001';

    private ContractCatalog $catalog;

    private DoubleServer $double;

    private TenantContext $tenant;

    private array $originalEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnvironment = [];
        foreach (['CONTENT_COMMERCE_URL', 'CONTENT_COMMERCE_CREDENTIAL'] as $name) {
            $this->originalEnvironment[$name] = getenv($name);
            putenv($name);
        }
        $this->catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($this->catalog->contractsDir, 'commerce', 'content',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/content-entitlements-'.bin2hex(random_bytes(4)), $autoload))->start();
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

    public function test_reads_current_boolean_and_nullable_legacy_string_without_positive_cache(): void
    {
        $reader = $this->reader();
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            foreach ([true, false] as $enabled) {
                $this->double->plan(['commerce.entitlements.check' => ['scenario' => 'success', 'data' => ['result' => $enabled]]]);
                self::assertSame($enabled, $reader->isAgentEnabled(self::SCHOOL, 'content_video_gen'));
            }
            foreach (['opaque-legacy-credit-reference', null] as $grant) {
                $this->double->plan(['commerce.entitlement_port.credit_grant' => ['scenario' => 'success', 'data' => ['result' => $grant]]]);
                self::assertSame($grant, $reader->creditGrant(self::SCHOOL));
            }
        });
    }

    public function test_exact_request_body_school_context_service_bearer_and_fresh_query_ids(): void
    {
        $requests = [];
        $reply = function (RequestInterface $request) use (&$requests): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $requests[] = $body;
            self::assertSame('POST', $request->getMethod());
            self::assertSame($this->double->endpoint()->authorization(), $request->getHeaderLine('Authorization'));
            self::assertSame($body['correlation_id'], $request->getHeaderLine('X-Correlation-Id'));
            self::assertSame(['operation_id', 'correlation_id', 'causation_id', 'actor_credential', 'scope', 'reason', 'payload'], array_keys($body));
            self::assertNull($body['actor_credential']);
            self::assertNull($body['causation_id']);
            self::assertNull($body['reason']);
            $grant = str_contains($request->getUri()->getPath(), 'credit-grant');
            self::assertSame($grant ? '/internal/v1/entitlement-port/credit-grant' : '/internal/v1/entitlements/check', $request->getUri()->getPath());
            self::assertSame(['type' => 'school', 'owner' => 'commerce', 'id' => self::SCHOOL,
                'purpose' => $grant ? 'entitlement_port.credit_grant' : 'entitlements.check'], $body['scope']);
            self::assertSame($grant ? ['school_id' => self::SCHOOL] : ['school_id' => self::SCHOOL, 'agent_code' => 'content_video_gen'], $body['payload']);

            return new Response(200, [], json_encode(['operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => $grant ? 'opaque-legacy-credit-reference' : true]], JSON_THROW_ON_ERROR));
        };
        $reader = $this->mockReader([$reply, $reply]);
        $this->app->make('request')->headers->set('X-Actor-Credential', 'opaque-human-credential-is-not-service-authority');
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            self::assertTrue($reader->isAgentEnabled(self::SCHOOL, 'content_video_gen'));
            self::assertSame('opaque-legacy-credit-reference', $reader->creditGrant(self::SCHOOL));
        });
        self::assertNotSame($requests[0]['operation_id'], $requests[1]['operation_id']);
        self::assertNotSame($requests[0]['correlation_id'], $requests[1]['correlation_id']);
    }

    public function test_owner_errors_timeouts_and_bad_service_credentials_refuse_both_reads(): void
    {
        $reader = $this->reader();
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            foreach (['reject', 'unavailable', 'not_found', 'stale', 'timeout'] as $scenario) {
                $plan = ['scenario' => $scenario, 'delay_ms' => 250];
                $this->double->plan(['commerce.entitlements.check' => $plan, 'commerce.entitlement_port.credit_grant' => $plan]);
                $this->unavailable(fn () => $reader->isAgentEnabled(self::SCHOOL, 'content_video_gen'));
                $this->unavailable(fn () => $reader->creditGrant(self::SCHOOL));
            }
            $endpoint = $this->double->endpoint();
            $bad = new HttpEntitlementPort(new WireClient($this->catalog,
                new OwnerEndpoint('content', 'commerce', $endpoint->baseUrl, str_repeat('x', 40), true)), $this->tenant);
            $this->unavailable(fn () => $bad->isAgentEnabled(self::SCHOOL, 'content_video_gen'));
            $this->unavailable(fn () => $bad->creditGrant(self::SCHOOL));
        });
    }

    public function test_pending_malformed_missing_and_mismatched_replies_never_become_a_decision(): void
    {
        foreach (['isAgentEnabled', 'creditGrant'] as $method) {
            foreach (['pending', 'wrong_type', 'missing_result', 'wrong_operation', 'non_json'] as $scenario) {
                $reply = static function (RequestInterface $request) use ($method, $scenario): Response {
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $result = $method === 'isAgentEnabled' ? true : 'opaque-legacy-credit-reference';
                    $response = ['operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result]];
                    if ($scenario === 'pending') {
                        $response['status'] = 'pending';
                    } elseif ($scenario === 'wrong_type') {
                        $response['data']['result'] = $method === 'isAgentEnabled' ? 'true' : true;
                    } elseif ($scenario === 'missing_result') {
                        $response['data'] = new \stdClass;
                    } elseif ($scenario === 'wrong_operation') {
                        $response['operation_id'] = '01920000-0000-7000-8000-000000000099';
                    }

                    return new Response(200, [], $scenario === 'non_json' ? '<html>gateway</html>' : json_encode($response, JSON_THROW_ON_ERROR));
                };
                $reader = $this->mockReader([$reply]);
                $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => $this->unavailable(fn () => $reader->$method(self::SCHOOL, 'content_video_gen')));
            }
        }
    }

    public function test_foreign_platform_other_scopes_and_blank_agent_refuse_before_transport(): void
    {
        $reader = $this->mockReader([]);
        foreach ([TenantKey::platform(), new TenantKey('club', self::SCHOOL), new TenantKey('school', '01920000-0000-7000-8000-000000000002')] as $scope) {
            $this->tenant->runFor($scope, function () use ($reader): void {
                foreach (['isAgentEnabled', 'creditGrant'] as $method) {
                    try {
                        $reader->$method(self::SCHOOL, 'content_video_gen');
                        self::fail('A foreign or non-school scope must not reach Commerce.');
                    } catch (LogicException $error) {
                        self::assertNotSame('', $error->getMessage());
                    }
                }
            });
        }
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => $this->unavailable(fn () => $reader->isAgentEnabled(self::SCHOOL, ' ')));
    }

    public function test_caller_transaction_refuses_before_transport(): void
    {
        $reader = $this->mockReader([]);
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            DB::transaction(function () use ($reader): void {
                foreach (['isAgentEnabled', 'creditGrant'] as $method) {
                    try {
                        $reader->$method(self::SCHOOL, 'content_video_gen');
                        self::fail('Owner IO must stay outside the caller transaction.');
                    } catch (LogicException $error) {
                        self::assertSame('Commerce entitlement IO requires no caller transaction.', $error->getMessage());
                    }
                }
            });
        });
    }

    public function test_provider_configuration_and_production_denials_remain_explicit(): void
    {
        self::assertInstanceOf(CommerceEntitlementPort::class, app(EntitlementPort::class));
        $this->unavailable(fn () => app(EntitlementPort::class)->creditGrant(self::SCHOOL));
        $endpoint = $this->double->endpoint();
        putenv('CONTENT_COMMERCE_URL='.$endpoint->baseUrl);
        putenv('CONTENT_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
        self::assertInstanceOf(HttpEntitlementPort::class, app(EntitlementPort::class));
        $this->double->plan(['commerce.entitlements.check' => ['scenario' => 'success', 'data' => ['result' => false]]]);
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => self::assertFalse(app(EntitlementPort::class)->isAgentEnabled(self::SCHOOL, 'content_video_gen')));
        putenv('CONTENT_COMMERCE_CREDENTIAL=short');
        self::assertInstanceOf(CommerceEntitlementPort::class, app(EntitlementPort::class));

        $this->app->instance('env', 'production');
        foreach (['content.application.content.pipeline.firecontentmoduleedge.execute', 'content.application.content.publication.publicationguards.canPublish'] as $capability) {
            $this->unavailable(fn () => ServiceCatalog::requireCapability($capability, 'content'));
        }
        putenv('CONTENT_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
        $this->expectException(WireConfigurationError::class);
        app(EntitlementPort::class);
    }

    private function reader(): HttpEntitlementPort
    {
        return new HttpEntitlementPort(new WireClient($this->catalog, $this->double->endpoint(), ['default' => 0.1]), $this->tenant);
    }

    private function mockReader(array $replies): HttpEntitlementPort
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler($replies))]);

        return new HttpEntitlementPort(new WireClient($this->catalog, $this->double->endpoint(), http: $http), $this->tenant);
    }

    private function unavailable(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('An unanswered or malformed owner read must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}
