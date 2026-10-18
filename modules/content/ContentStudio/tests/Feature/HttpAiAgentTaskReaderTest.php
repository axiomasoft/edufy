<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use Composer\Autoload\ClassLoader;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Infrastructure\Clients\Ai\HttpAgentTaskReader;
use ContentStudio\Infrastructure\Unavailable\AiAgentRunner;
use ContentStudio\Infrastructure\Unavailable\AiAgentTaskReader;
use ContentStudio\Infrastructure\Unavailable\AiProductionProvenance;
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
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** Named AI/content DoubleServer proves consumer scalars only, without AI producer or publication authority. */
final class HttpAiAgentTaskReaderTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const string OTHER_SCHOOL = '01920000-0000-7000-8000-000000000002';

    private const string TASK = '01920000-0000-7000-8000-000000000003';

    private const array OPERATIONS = [
        'status' => ['ai.runs.status', '/internal/v1/runs/status'],
        'isAwaitingConfirmation' => ['ai.agent_task_reader.is_awaiting_confirmation', '/internal/v1/agent-task-reader/is-awaiting-confirmation'],
        'isAttested' => ['ai.agent_task_reader.is_attested', '/internal/v1/agent-task-reader/is-attested'],
        'isCancellable' => ['ai.agent_task_reader.is_cancellable', '/internal/v1/agent-task-reader/is-cancellable'],
    ];

    private ContractCatalog $catalog;

    private DoubleServer $double;

    private TenantContext $tenant;

    private array $originalEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnvironment = [];
        foreach (['CONTENT_AI_URL', 'CONTENT_AI_CREDENTIAL'] as $name) {
            $this->originalEnvironment[$name] = getenv($name);
            putenv($name);
        }
        $this->catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($this->catalog->contractsDir, 'ai', 'content',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/content-ai-scalars-'.bin2hex(random_bytes(4)), $autoload))->start();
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

    public function test_reads_current_scalar_answers_without_cache_or_status_inference(): void
    {
        $reader = $this->reader();
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            foreach (self::OPERATIONS as $method => [$operation]) {
                foreach ($method === 'status' ? ['completed', 'awaiting_confirmation'] : [true, false] as $answer) {
                    $this->double->plan([$operation => ['scenario' => 'success', 'data' => ['result' => $answer]]]);
                    self::assertSame($answer, $reader->$method(self::TASK));
                }
            }
            $this->double->plan([
                'ai.runs.status' => ['scenario' => 'success', 'data' => ['result' => 'completed']],
                'ai.agent_task_reader.is_attested' => ['scenario' => 'success', 'data' => ['result' => false]],
                'ai.agent_task_reader.is_awaiting_confirmation' => ['scenario' => 'unavailable'],
            ]);
            self::assertSame('completed', $reader->status(self::TASK));
            self::assertFalse($reader->isAttested(self::TASK));
            $this->unavailable(fn () => $reader->isAwaitingConfirmation(self::TASK), 'ai.agent_task_reader.is_awaiting_confirmation', 'wire:unavailable:not_applied');
        });
    }

    public function test_exact_query_body_service_bearer_fresh_ids_and_current_school_on_every_call(): void
    {
        $requests = [];
        $replies = [];
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $school) {
            foreach (self::OPERATIONS as $method => [$operation, $route]) {
                $replies[] = function (RequestInterface $request) use (&$requests, $school, $method, $operation, $route): Response {
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $requests[] = $body;
                    self::assertSame('POST', $request->getMethod());
                    self::assertSame($route, $request->getUri()->getPath());
                    self::assertSame($this->double->endpoint()->authorization(), $request->getHeaderLine('Authorization'));
                    self::assertSame($body['correlation_id'], $request->getHeaderLine('X-Correlation-Id'));
                    self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
                    self::assertSame(['operation_id', 'correlation_id', 'causation_id', 'actor_credential', 'scope', 'reason', 'payload'], array_keys($body));
                    self::assertNull($body['actor_credential']);
                    self::assertNull($body['causation_id']);
                    self::assertNull($body['reason']);
                    self::assertSame(['task_id' => self::TASK], $body['payload']);
                    self::assertSame(['type' => 'school', 'owner' => 'ai', 'id' => $school, 'purpose' => substr($operation, 3)], $body['scope']);
                    foreach (['operation_id', 'correlation_id'] as $key) {
                        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $body[$key]);
                    }

                    return new Response(200, [], json_encode(['operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                        'data' => ['result' => $method === 'status' ? 'running' : false]], JSON_THROW_ON_ERROR));
                };
            }
        }
        $reader = $this->mockReader($replies);
        $this->app->make('request')->headers->set('X-Actor-Credential', 'opaque-human-credential-is-not-service-authority');
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $school) {
            $this->tenant->runFor(new TenantKey('school', $school), function () use ($reader): void {
                foreach (array_keys(self::OPERATIONS) as $method) {
                    self::assertSame($method === 'status' ? 'running' : false, $reader->$method(self::TASK));
                }
            });
        }
        $ids = [...array_column($requests, 'operation_id'), ...array_column($requests, 'correlation_id')];
        self::assertCount(16, array_unique($ids));
    }

    public function test_owner_errors_timeouts_and_wrong_service_bearer_refuse_all_scalars(): void
    {
        $reader = $this->reader();
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            foreach (['reject' => 'invalid', 'unavailable' => 'unavailable', 'not_found' => 'not_found', 'stale' => 'stale_revision'] as $scenario => $code) {
                $this->double->plan(array_fill_keys(array_column(self::OPERATIONS, 0), ['scenario' => $scenario]));
                foreach (self::OPERATIONS as $method => [$operation]) {
                    $this->unavailable(fn () => $reader->$method(self::TASK), $operation, 'wire:'.$code.':not_applied');
                }
            }
            $endpoint = $this->double->endpoint();
            $bad = new HttpAgentTaskReader(new WireClient($this->catalog,
                new OwnerEndpoint('content', 'ai', $endpoint->baseUrl, str_repeat('x', 40), true)), $this->tenant);
            foreach (self::OPERATIONS as $method => [$operation]) {
                $this->unavailable(fn () => $bad->$method(self::TASK), $operation, 'wire:unauthenticated:not_applied');
            }
            $this->double->plan(array_fill_keys(array_column(self::OPERATIONS, 0), ['scenario' => 'timeout', 'delay_ms' => 250]));
            foreach (self::OPERATIONS as $method => [$operation]) {
                $this->unavailable(fn () => $reader->$method(self::TASK), $operation, 'wire:timeout:unknown');
            }
        });
    }

    public function test_transport_failures_are_not_retried_or_converted_to_false(): void
    {
        foreach (self::OPERATIONS as $method => [$operation]) {
            foreach (['connect', 'timeout'] as $failure) {
                $attempts = 0;
                $reply = static function (RequestInterface $request) use (&$attempts, $failure): never {
                    $attempts++;
                    throw $failure === 'connect' ? new ConnectException('offline', $request) : new RequestException('timeout', $request);
                };
                $reader = $this->mockReader([$reply, $reply]);
                $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => $this->unavailable(
                    fn () => $reader->$method(self::TASK), $operation, $failure === 'connect' ? 'wire:unavailable:not_applied' : 'wire:timeout:unknown',
                ));
                self::assertSame(1, $attempts);
            }
        }
    }

    public function test_pending_malformed_and_mismatched_replies_never_become_owner_answers(): void
    {
        foreach (self::OPERATIONS as $method => [$operation]) {
            foreach (['pending', 'wrong_type', 'null', 'missing_result', 'wrong_operation', 'non_json', 'extra_data', 'wrong_status'] as $scenario) {
                $reply = static function (RequestInterface $request) use ($method, $scenario): Response {
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $response = ['operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                        'data' => ['result' => $method === 'status' ? 'completed' : true]];
                    if ($scenario === 'pending') {
                        $response['status'] = 'pending';
                    } elseif ($scenario === 'wrong_type') {
                        $response['data']['result'] = $method === 'status' ? true : 'true';
                    } elseif ($scenario === 'null') {
                        $response['data']['result'] = null;
                    } elseif ($scenario === 'missing_result') {
                        $response['data'] = new \stdClass;
                    } elseif ($scenario === 'wrong_operation') {
                        $response['operation_id'] = '01920000-0000-7000-8000-000000000099';
                    } elseif ($scenario === 'extra_data') {
                        $response['data']['attested'] = true;
                    } elseif ($scenario === 'wrong_status') {
                        $response['status'] = 'completed';
                    }

                    return new Response(200, [], $scenario === 'non_json' ? '<html>gateway</html>' : json_encode($response, JSON_THROW_ON_ERROR));
                };
                $reader = $this->mockReader([$reply]);
                $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => $this->unavailable(
                    fn () => $reader->$method(self::TASK), $operation,
                    $scenario === 'pending' ? 'wire:incomplete_reply:unknown' : 'wire:contract_violation:unknown',
                ));
            }
        }
    }

    public function test_missing_platform_and_other_tenant_scopes_refuse_before_transport(): void
    {
        $reader = $this->mockReader([]);
        $this->tenant->clear();
        $scopes = [null, TenantKey::platform(), new TenantKey('club', self::SCHOOL), new TenantKey('ministry', self::SCHOOL), new TenantKey('person', self::SCHOOL)];
        foreach ($scopes as $scope) {
            $attempt = function () use ($reader): void {
                foreach (array_keys(self::OPERATIONS) as $method) {
                    try {
                        $reader->$method(self::TASK);
                        self::fail('A missing or non-school scope must not reach AI.');
                    } catch (LogicException $error) {
                        self::assertNotSame('', $error->getMessage());
                    }
                }
            };
            $scope === null ? $attempt() : $this->tenant->runFor($scope, $attempt);
        }
    }

    public function test_caller_transaction_refuses_before_transport(): void
    {
        $reader = $this->mockReader([]);
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            DB::transaction(function () use ($reader): void {
                foreach (array_keys(self::OPERATIONS) as $method) {
                    try {
                        $reader->$method(self::TASK);
                        self::fail('Owner IO must stay outside the caller transaction.');
                    } catch (LogicException $error) {
                        self::assertSame('AI task IO requires no caller transaction.', $error->getMessage());
                    }
                }
            });
        });
    }

    public function test_unsupported_output_refuses_before_io_even_when_configured_and_in_school_scope(): void
    {
        $reader = $this->mockReader([]);
        $this->unavailable(fn () => $reader->output(self::TASK), 'content.ai.agent_task_reader.output', 'pending:content.ai.agent_task_reader.output:incompatible_output_contract');
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            $this->unavailable(fn () => $reader->output(self::TASK), 'content.ai.agent_task_reader.output', 'pending:content.ai.agent_task_reader.output:incompatible_output_contract');
            DB::transaction(fn () => $this->unavailable(fn () => $reader->output(self::TASK), 'content.ai.agent_task_reader.output', 'pending:content.ai.agent_task_reader.output:incompatible_output_contract'));
        });
    }

    public function test_provider_default_partial_and_configured_bindings_preserve_unavailable_remainder(): void
    {
        foreach ([[null, null], [$this->double->endpoint()->baseUrl, null], [null, str_repeat('x', 40)], [$this->double->endpoint()->baseUrl, 'short']] as [$url, $secret]) {
            putenv($url === null ? 'CONTENT_AI_URL' : 'CONTENT_AI_URL='.$url);
            putenv($secret === null ? 'CONTENT_AI_CREDENTIAL' : 'CONTENT_AI_CREDENTIAL='.$secret);
            self::assertInstanceOf(AiAgentTaskReader::class, app(AgentTaskReader::class));
            foreach (array_keys(self::OPERATIONS) as $method) {
                $this->unavailable(fn () => app(AgentTaskReader::class)->$method(self::TASK), 'content.ai.agent_task_reader.'.$method, 'pending:content.ai.agent_task_reader.'.$method);
            }
        }
        $endpoint = $this->double->endpoint();
        putenv('CONTENT_AI_URL='.$endpoint->baseUrl);
        putenv('CONTENT_AI_CREDENTIAL='.substr($endpoint->authorization(), 7));
        self::assertInstanceOf(HttpAgentTaskReader::class, app(AgentTaskReader::class));
        $this->double->plan(['ai.runs.status' => ['scenario' => 'success', 'data' => ['result' => 'running']]]);
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => self::assertSame('running', app(AgentTaskReader::class)->status(self::TASK)));
        $this->unavailable(fn () => app(AgentTaskReader::class)->output(self::TASK), 'content.ai.agent_task_reader.output', 'pending:content.ai.agent_task_reader.output:incompatible_output_contract');
        self::assertInstanceOf(AiAgentRunner::class, app(AgentRunner::class));
        self::assertInstanceOf(AiProductionProvenance::class, app(ProductionProvenance::class));
    }

    public function test_production_https_credentials_and_publication_denials_are_preserved(): void
    {
        $this->app->instance('env', 'production');
        self::assertInstanceOf(AiAgentTaskReader::class, app(AgentTaskReader::class));
        foreach (['content.application.content.pipeline.firecontentmoduleedge.execute', 'content.application.content.publication.publicationguards.canPublish'] as $capability) {
            try {
                ServiceCatalog::requireCapability($capability, 'content');
                self::fail('Production publication capability must remain closed.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame($capability, $error->operation);
            }
        }
        foreach ([[$this->double->endpoint()->baseUrl, str_repeat('x', 40)], ['https://ai.invalid', 'test-'.str_repeat('x', 40)]] as [$url, $secret]) {
            putenv('CONTENT_AI_URL='.$url);
            putenv('CONTENT_AI_CREDENTIAL='.$secret);
            try {
                app(AgentTaskReader::class);
                self::fail('Production must refuse HTTP and test credentials.');
            } catch (WireConfigurationError $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    private function reader(): HttpAgentTaskReader
    {
        return new HttpAgentTaskReader(new WireClient($this->catalog, $this->double->endpoint(), ['default' => 0.1]), $this->tenant);
    }

    private function mockReader(array $replies): HttpAgentTaskReader
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler($replies))]);

        return new HttpAgentTaskReader(new WireClient($this->catalog, $this->double->endpoint(), http: $http), $this->tenant);
    }

    private function unavailable(callable $attempt, string $operation, string $reason): void
    {
        try {
            $attempt();
            self::fail('An unsupported, unanswered or malformed owner read must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame($operation, $error->operation);
            self::assertSame('ai', $error->owner);
            self::assertSame($reason, $error->reason);
        }
    }
}
