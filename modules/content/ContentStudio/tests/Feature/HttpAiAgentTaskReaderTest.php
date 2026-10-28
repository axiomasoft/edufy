<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use Composer\Autoload\ClassLoader;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Infrastructure\Clients\Ai\HttpAgentRuns;
use ContentStudio\Infrastructure\Unavailable\AiAgentTaskReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** Migrated task reads: explicit actor context, consolidated contract, no unsigned legacy fallback. */
final class HttpAiAgentTaskReaderTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const TASK = '01920000-0000-7000-8000-000000000002';

    private DoubleServer $server;

    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CONTENT_AI_URL', 'CONTENT_AI_CREDENTIAL'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->server = (new DoubleServer(dirname(__DIR__, 5).'/contracts', 'ai', 'content',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/content-ai-read-'.bin2hex(random_bytes(4)), $autoload))->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function test_configured_endpoint_and_ambient_headers_cannot_authorize_default_task_disclosure(): void
    {
        putenv('CONTENT_AI_URL='.$this->server->endpoint()->baseUrl);
        putenv('CONTENT_AI_CREDENTIAL='.substr($this->server->endpoint()->authorization(), 7));
        app('request')->headers->set('X-Actor-Credential', 'content-audience-only');
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            self::assertInstanceOf(AiAgentTaskReader::class, app(AgentTaskReader::class));
            foreach (['status', 'output', 'isAttested', 'isAwaitingConfirmation', 'isCancellable'] as $method) {
                $this->unavailable(fn () => app(AgentTaskReader::class)->$method(self::TASK));
            }
            $context = $this->context();
            self::assertInstanceOf(HttpAgentRuns::class, app()->makeWith(AgentTaskReader::class, ['context' => $context]));
        });
    }

    public function test_consolidated_reads_send_exact_actor_and_scope_and_preserve_independent_answers(): void
    {
        $context = $this->context();
        $answers = ['status' => 'completed', 'isAwaitingConfirmation' => false, 'isAttested' => false,
            'isCancellable' => true, 'output' => ['proposal' => 'owner-output']];
        $includes = ['status' => 'status', 'isAwaitingConfirmation' => 'flags', 'isAttested' => 'flags',
            'isCancellable' => 'flags', 'output' => 'output'];
        $calls = 0;
        $http = new MockHandler;
        foreach ($answers as $method => $answer) {
            $http->append(function (RequestInterface $request) use ($context, $method, $includes, &$calls): Response {
                $calls++;
                self::assertSame('/internal/v1/runs/read', $request->getUri()->getPath());
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($context->actorCredential, $body['actor_credential']);
                self::assertSame($context->scope, $body['scope']);
                self::assertSame($context->operationId, $body['operation_id']);
                self::assertSame(['task_ids' => [self::TASK], 'include' => [$includes[$method]]], $body['payload']);

                return $this->response($context);
            });
        }
        $reader = $this->reader($http, $context);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader, $answers): void {
            foreach ($answers as $method => $answer) {
                self::assertSame($answer, $reader->$method(self::TASK));
            }
        });
        self::assertSame(5, $calls);
    }

    public function test_consolidated_read_denial_and_pending_never_fall_back_to_legacy_endpoints(): void
    {
        $context = $this->context();
        $calls = 0;
        $http = new MockHandler([
            function () use ($context, &$calls): Response {
                $calls++;

                return new Response(403, [], json_encode(['operation_id' => $context->operationId,
                    'error' => 'forbidden', 'message' => 'denied', 'outcome' => 'not_applied', 'retryable' => false]));
            },
            function () use ($context, &$calls): Response {
                $calls++;

                return $this->response($context, 'pending');
            },
        ]);
        $reader = $this->reader($http, $context);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            $this->unavailable(fn () => $reader->status(self::TASK));
            $this->unavailable(fn () => $reader->output(self::TASK));
        });
        self::assertSame(2, $calls);
        self::assertSame(0, $http->count());
    }

    public function test_migrated_reader_refuses_other_tenant_and_caller_transaction_before_http(): void
    {
        $http = new MockHandler;
        $reader = $this->reader($http, $this->context());
        app(TenantContext::class)->runFor(new TenantKey('school', self::TASK), fn () => $this->unavailable(fn () => $reader->status(self::TASK)));
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($reader): void {
            DB::beginTransaction();
            try {
                $reader->status(self::TASK);
                self::fail('Task IO must run outside caller locks.');
            } catch (LogicException $error) {
                self::assertSame('AI IO requires no caller transaction.', $error->getMessage());
            } finally {
                DB::rollBack();
            }
        });
        self::assertSame(0, $http->count());
    }

    private function reader(MockHandler $http, CallContext $context): HttpAgentRuns
    {
        return new HttpAgentRuns(new WireClient(new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
            $this->server->endpoint(), http: new Client(['handler' => HandlerStack::create($http)])),
            app(TenantContext::class), $context);
    }

    private function context(): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => 'runs.read'], 'ai-audience-credential');
    }

    private function response(CallContext $context, string $status = 'done'): Response
    {
        return new Response(200, [], json_encode(['operation_id' => $context->operationId, 'status' => $status, 'revision' => null,
            'data' => ['runs' => [['task_id' => self::TASK, 'status' => 'completed', 'awaiting_confirmation' => false,
                'attested' => false, 'cancellable' => true, 'output' => ['proposal' => 'owner-output'], 'provenance' => null]]]], JSON_THROW_ON_ERROR));
    }

    private function unavailable(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Unproven task disclosure must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('ai', $error->owner);
        }
    }
}
