<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit\Clients\Ai;

use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentRunRequest;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Infrastructure\Clients\Ai\HttpAgentRuns;
use ContentStudio\Infrastructure\Clients\Ai\HttpAgentTaskReader;
use ContentStudio\Infrastructure\Unavailable\AiAgentRunner;
use ContentStudio\Infrastructure\Unavailable\AiAgentTaskReader;
use ContentStudio\Infrastructure\Unavailable\AiProductionProvenance;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Scoped consumer mapping and wire validation; no claim of owner readiness or integration. */
final class HttpAgentRunsTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const string TASK = '01920000-0000-7000-8000-000000000002';

    private const string OTHER = '01920000-0000-7000-8000-000000000003';

    private const string ACTOR = '01920000-0000-7000-8000-000000000004';

    private TenantContext $tenant;

    private MockHandler $http;

    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->http = new MockHandler;
        // The unit contour permits no SQL; the adapter must check this before any HTTP request.
        // Keep the manager's connection lifecycle available to ServiceTestCase during teardown.
        DB::partialMock()->shouldReceive('transactionLevel')->andReturn(0)->byDefault();
    }

    public function test_run_maps_all_fields_and_reuses_the_callers_persisted_intent(): void
    {
        $context = $this->context('runs.request');
        $runner = $this->client($context);
        $request = new AgentRunRequest('content_script_writer', self::SCHOOL, ['prompt' => 'script', 'nested' => ['a' => 1]],
            'cnt_modules', self::OTHER, self::OTHER, self::ACTOR, externalSessionId: self::OTHER, estimate: '1.2500');
        foreach ([false, true] as $reused) {
            $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'queued', 'reused' => $reused]], 202, 'pending');
            $handle = $this->inSchool(fn () => $runner->run($request));
            self::assertSame(self::TASK, $handle->taskId);
            self::assertSame('queued', $handle->status);
            self::assertSame($reused, $handle->reused);
        }
        self::assertCount(2, $this->history);
        $bodies = $this->bodies();
        self::assertSame($bodies[0], $bodies[1]);
        self::assertSame($context->operationId, $bodies[0]['operation_id']);
        self::assertSame($context->actorCredential, $bodies[0]['actor_credential']);
        self::assertSame($context->scope, $bodies[0]['scope']);
        self::assertNull($bodies[0]['expected_revision']);
        self::assertSame(['request' => [
            'agent_code' => 'content_script_writer', 'school_id' => self::SCHOOL,
            'input' => $request->input, 'subject_type' => 'cnt_modules', 'subject_id' => self::OTHER,
            'student_id' => self::OTHER, 'initiated_by' => self::ACTOR, 'credit_account_id' => null,
            'external_session_id' => self::OTHER, 'estimate' => '1.2500',
        ]], $bodies[0]['payload']);
        foreach ($this->history as $call) {
            self::assertSame('POST', $call['request']->getMethod());
            self::assertSame('/internal/v1/runs/request', $call['request']->getUri()->getPath());
            self::assertSame('Bearer '.str_repeat('x', 40), $call['request']->getHeaderLine('Authorization'));
            self::assertSame($context->correlationId, $call['request']->getHeaderLine('X-Correlation-Id'));
        }
    }

    public function test_empty_run_input_and_optional_reused_are_supported_without_fabricating_a_completion(): void
    {
        $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'running']], 202, 'pending');
        $handle = $this->inSchool(fn () => $this->client($this->context('runs.request'))->run($this->request()));
        self::assertFalse($handle->reused);
        self::assertSame('running', $handle->status);
        self::assertSame([], $this->bodies()[0]['payload']['request']['input']);
    }

    public function test_reads_explicit_fields_with_exact_includes_and_no_status_inference_or_cache(): void
    {
        $reader = $this->client($this->context('runs.read'));
        $cases = [
            ['status', 'status', 'completed'], ['output', 'output', ['scenes' => [['text' => 'draft']]]],
            ['isAwaitingConfirmation', 'flags', true], ['isAttested', 'flags', false], ['isCancellable', 'flags', true],
        ];
        foreach ($cases as [$method, $include, $expected]) {
            $this->reply(['runs' => [$this->runRow(['status' => 'completed', 'awaiting_confirmation' => true,
                'attested' => false, 'cancellable' => true, 'output' => ['scenes' => [['text' => 'draft']]]])]]);
            self::assertSame($expected, $this->inSchool(fn () => $reader->$method(self::TASK)));
            $body = $this->bodies()[array_key_last($this->history)];
            self::assertSame(['task_ids' => [self::TASK], 'include' => [$include]], $body['payload']);
            self::assertArrayNotHasKey('expected_revision', $body);
            self::assertSame('/internal/v1/runs/read', $this->history[array_key_last($this->history)]['request']->getUri()->getPath());
        }
        foreach ([null, [], ['item'], ['script' => 'revised']] as $output) {
            $this->reply(['runs' => [$this->runRow(['output' => $output])]]);
            self::assertSame($output, $this->inSchool(fn () => $reader->output(self::TASK)));
        }
        self::assertCount(9, $this->history);
    }

    public function test_provenance_returns_task_keyed_values_and_batches_unique_ids_at_the_owner_limit(): void
    {
        $reader = $this->client($this->context('runs.read'));
        $ids = array_map(static fn (int $n): string => sprintf('01920000-0000-7000-8000-%012d', $n), range(10, 110));
        foreach (array_chunk($ids, 100) as $chunk) {
            $this->reply(['runs' => array_map(fn (string $id): array => $this->runRow(['task_id' => $id]), array_reverse($chunk))]);
        }
        $summaries = $this->inSchool(fn () => $reader->taskSummaries([...$ids, $ids[0]]));
        self::assertCount(101, $summaries);
        self::assertSame(['agent_code' => 'content_script_writer', 'model' => 'owner-model'], $summaries[$ids[0]]);
        self::assertSame(['task_ids' => array_slice($ids, 0, 100), 'include' => ['provenance']], $this->bodies()[0]['payload']);
        self::assertSame(['task_ids' => [$ids[100]], 'include' => ['provenance']], $this->bodies()[1]['payload']);
        $this->reply(['runs' => [$this->runRow()]]);
        self::assertSame([self::TASK => str_repeat('a', 64)], $this->inSchool(fn () => $reader->promptHashes([self::TASK, self::TASK])));
        self::assertSame([], $reader->taskSummaries([]));
        self::assertSame([], $reader->promptHashes([]));
        self::assertCount(3, $this->history);
    }

    public function test_provenance_never_invents_missing_disclosure_or_prompt_hash_and_keeps_nullable_model(): void
    {
        $reader = $this->client($this->context('runs.read'));
        foreach (['taskSummaries', 'promptHashes'] as $method) {
            $this->reply(['runs' => [$this->runRow(['provenance' => null])]]);
            $this->unavailable(fn () => $this->inSchool(fn () => $reader->$method([self::TASK])), 'wire:unavailable:unknown');
        }
        $row = $this->runRow();
        $row['provenance']['summary']['model'] = null;
        $this->reply(['runs' => [$row]]);
        self::assertNull($this->inSchool(fn () => $reader->taskSummaries([self::TASK]))[self::TASK]['model']);
        $row['provenance']['prompt_hash'] = null;
        $this->reply(['runs' => [$row]]);
        $this->unavailable(fn () => $this->inSchool(fn () => $reader->promptHashes([self::TASK])), 'wire:unavailable:unknown');
    }

    public function test_price_preserves_exact_decimal_and_explicit_absence_and_does_not_cache(): void
    {
        // The owner catalog uses the service bearer and school scope; it does not require an actor credential.
        $context = $this->context('agents.read');
        $reader = $this->client(new CallContext($context->operationId, $context->correlationId, $context->scope));
        foreach (['1234567890.1234', null, '0.0000'] as $price) {
            $this->reply(['agents' => [['agent_code' => 'content_video_gen', 'credit_price' => $price]]]);
            self::assertSame($price, $this->inSchool(fn () => $reader->agentCreditPrice('content_video_gen')));
        }
        self::assertCount(3, $this->history);
        self::assertSame(['agent_codes' => ['content_video_gen']], $this->bodies()[0]['payload']);
        self::assertSame('/internal/v1/agents/read', $this->history[0]['request']->getUri()->getPath());
    }

    public function test_missing_duplicate_extra_and_foreign_rows_never_become_partial_provenance(): void
    {
        $reader = $this->client($this->context('runs.read'));
        foreach ([[], [$this->runRow()], [$this->runRow(), $this->runRow()],
            [$this->runRow(), $this->runRow(['task_id' => self::SCHOOL])],
            [$this->runRow(), $this->runRow(['task_id' => self::OTHER]), $this->runRow(['task_id' => self::SCHOOL])]] as $rows) {
            $this->reply(['runs' => $rows]);
            $this->unavailable(fn () => $this->inSchool(fn () => $reader->taskSummaries([self::TASK, self::OTHER])), 'wire:contract_violation:unknown');
        }
        $row = $this->runRow();
        $row['provenance']['summary']['agent_code'] = 'content_video_gen';
        $this->reply(['runs' => [$row]]);
        $this->unavailable(fn () => $this->inSchool(fn () => $reader->taskSummaries([self::TASK])), 'wire:contract_violation:unknown');
    }

    public function test_pending_malformed_and_mismatched_replies_fail_closed_for_every_operation(): void
    {
        $cases = [
            ['runs.request', fn ($client) => $client->run($this->request()), 202,
                ['result' => ['task_id' => self::TASK, 'status' => 'queued']], 'done'],
            ['runs.request', fn ($client) => $client->run($this->request()), 202,
                ['result' => ['task_id' => 'invalid', 'status' => 'queued']], 'pending'],
            ['runs.read', fn ($client) => $client->output(self::TASK), 200, ['runs' => [$this->runRow()]], 'pending'],
            ['runs.read', fn ($client) => $client->isAttested(self::TASK), 200,
                ['runs' => [$this->runRow(['attested' => 'yes'])]], 'done'],
            ['runs.read', fn ($client) => $client->status(self::TASK), 200,
                ['runs' => [$this->runRow(['task_id' => self::OTHER])]], 'done'],
            ['agents.read', fn ($client) => $client->agentCreditPrice('content_video_gen'), 200,
                ['agents' => [['agent_code' => 'content_video_gen', 'credit_price' => '1.0000']]], 'pending'],
            ['agents.read', fn ($client) => $client->agentCreditPrice('content_video_gen'), 200,
                ['agents' => [['agent_code' => 'other', 'credit_price' => '1.0000']]], 'done'],
            ['agents.read', fn ($client) => $client->agentCreditPrice('content_video_gen'), 200,
                ['agents' => [['agent_code' => 'content_video_gen', 'credit_price' => 1.0]]], 'done'],
        ];
        foreach ($cases as [$purpose, $attempt, $http, $data, $status]) {
            $this->reply($data, $http, $status);
            $client = $this->client($this->context($purpose));
            $this->unavailable(fn () => $this->inSchool(fn () => $attempt($client)), 'wire:contract_violation:unknown');
        }
        $this->http->append(new Response(200, [], json_encode(['operation_id' => self::OTHER, 'status' => 'done',
            'revision' => null, 'data' => ['runs' => [$this->runRow()]]], JSON_THROW_ON_ERROR)));
        $this->unavailable(fn () => $this->inSchool(fn () => $this->client($this->context('runs.read'))->status(self::TASK)),
            'wire:contract_violation:unknown');
    }

    public function test_owner_denials_and_unknown_are_preserved_for_each_port_without_retry(): void
    {
        foreach ($this->attempts() as $purpose => $attempts) {
            foreach ($attempts as $attempt) {
                foreach ([['forbidden', 403, 'not_applied'], ['not_found', 404, 'not_applied'],
                    ['idempotency_conflict', 409, 'not_applied'], ['unavailable', 503, 'unknown']] as [$code, $http, $outcome]) {
                    $context = $this->context($purpose);
                    $this->http->append(new Response($http, [], json_encode([
                        'code' => $code, 'operation_id' => $context->operationId, 'correlation_id' => $context->correlationId,
                        'retryable' => false, 'outcome' => $outcome, 'details' => [],
                    ], JSON_THROW_ON_ERROR)));
                    $client = $this->client($context);
                    $before = count($this->history);
                    $this->unavailable(fn () => $this->inSchool(fn () => $attempt($client)), 'wire:'.$code.':'.$outcome);
                    self::assertCount($before + 1, $this->history);
                }
            }
        }
    }

    public function test_lost_command_reply_is_unknown_and_reconciliation_keeps_the_same_operation_id(): void
    {
        $context = $this->context('runs.request');
        $client = $this->client($context);
        // MockHandler turns returned exceptions into rejected promises that history middleware can observe.
        $this->http->append(static fn ($request) => new RequestException('lost reply', $request));
        $this->unavailable(fn () => $this->inSchool(fn () => $client->run($this->request())), 'wire:timeout:unknown');
        self::assertCount(1, $this->history);
        $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'queued', 'reused' => true]], 202, 'pending');
        self::assertTrue($this->inSchool(fn () => $client->run($this->request()))->reused);
        self::assertSame($this->bodies()[0], $this->bodies()[1]);
        $this->http->append(static fn ($request) => new ConnectException('not connected', $request));
        $this->unavailable(fn () => $this->inSchool(fn () => $client->run($this->request())), 'wire:unavailable:not_applied');
        self::assertCount(3, $this->history);
    }

    public function test_authorization_scope_and_transaction_guards_refuse_before_http_for_all_ports(): void
    {
        foreach ($this->attempts() as $purpose => $attempts) {
            foreach ($attempts as $attempt) {
                foreach ([TenantKey::platform(), new TenantKey('club', self::SCHOOL), new TenantKey('school', self::OTHER)] as $key) {
                    $client = $this->client($this->context($purpose));
                    $this->unavailable(fn () => $this->tenant->runFor($key, fn () => $attempt($client)), 'wire:forbidden:not_applied');
                }
                foreach ([['owner' => 'school'], ['purpose' => 'wrong'], ['type' => 'platform'], ['id' => self::OTHER]] as $scope) {
                    $context = $this->context($purpose, $scope);
                    $client = $this->client($context);
                    $this->unavailable(fn () => $this->inSchool(fn () => $attempt($client)), 'wire:forbidden:not_applied');
                }
                foreach ($purpose === 'agents.read' ? [] : [null, '   '] as $credential) {
                    $context = $this->context($purpose);
                    $client = $this->client(new CallContext($context->operationId, $context->correlationId, $context->scope, $credential));
                    $this->unavailable(fn () => $this->inSchool(fn () => $attempt($client)), 'wire:forbidden:not_applied');
                }
                DB::shouldReceive('transactionLevel')->andReturn(1)->byDefault();
                try {
                    $client = $this->client($this->context($purpose));
                    $this->inSchool(fn () => $attempt($client));
                    self::fail('Foreign IO under caller locks must be refused.');
                } catch (LogicException $error) {
                    self::assertSame('AI IO requires no caller transaction.', $error->getMessage());
                } finally {
                    DB::shouldReceive('transactionLevel')->andReturn(0)->byDefault();
                }
            }
        }
        $client = $this->client($this->context('runs.request'));
        $this->unavailable(fn () => $this->inSchool(fn () => $client->run(new AgentRunRequest('content_script_writer', self::OTHER, []))),
            'wire:forbidden:not_applied');
        $this->tenant->clear();
        try {
            $client->run($this->request());
            self::fail('A missing current tenant must be refused.');
        } catch (LogicException) {
            self::assertSame([], $this->history);
        }
        self::assertSame([], $this->history);
    }

    public function test_invalid_read_ids_are_denied_before_any_chunk_is_disclosed(): void
    {
        $reader = $this->client($this->context('runs.read'));
        $this->unavailable(fn () => $this->inSchool(fn () => $reader->taskSummaries([self::TASK, 'invalid'])), 'wire:invalid:not_applied');
        $this->unavailable(fn () => $this->inSchool(fn () => $reader->status('invalid')), 'wire:invalid:not_applied');
        self::assertSame([], $this->history);
    }

    public function test_prepared_client_does_not_cut_over_bindings_or_open_production_publication(): void
    {
        $names = ['CONTENT_AI_URL', 'CONTENT_AI_CREDENTIAL'];
        $saved = array_map(getenv(...), $names);
        try {
            foreach ($names as $name) {
                putenv($name);
            }
            self::assertInstanceOf(AiAgentRunner::class, app(AgentRunner::class));
            self::assertInstanceOf(AiAgentTaskReader::class, app(AgentTaskReader::class));
            self::assertInstanceOf(AiProductionProvenance::class, app(ProductionProvenance::class));
            putenv('CONTENT_AI_URL=https://ai.invalid');
            putenv('CONTENT_AI_CREDENTIAL='.str_repeat('x', 40));
            self::assertInstanceOf(AiAgentRunner::class, app(AgentRunner::class));
            self::assertInstanceOf(HttpAgentTaskReader::class, app(AgentTaskReader::class));
            self::assertInstanceOf(AiProductionProvenance::class, app(ProductionProvenance::class));
            $this->app->instance('env', 'production');
            foreach (['content.application.content.pipeline.firecontentmoduleedge.execute',
                'content.application.content.publication.publicationguards.canPublish'] as $capability) {
                try {
                    ServiceCatalog::requireCapability($capability, 'content');
                    self::fail('Prepared clients must not grant production readiness.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame($capability, $error->operation);
                }
            }
        } finally {
            foreach ($names as $i => $name) {
                putenv($saved[$i] === false ? $name : $name.'='.$saved[$i]);
            }
        }
    }

    private function client(CallContext $context): HttpAgentRuns
    {
        $stack = HandlerStack::create($this->http);
        $stack->push(Middleware::history($this->history));

        return new HttpAgentRuns(new WireClient(new ContractCatalog(dirname(__DIR__, 7).'/contracts'),
            new OwnerEndpoint('content', 'ai', 'http://127.0.0.1:9', str_repeat('x', 40), true),
            http: new Client(['handler' => $stack])), $this->tenant, $context);
    }

    private function context(string $purpose, array $scope = []): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            array_replace(['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => $purpose], $scope),
            'opaque-principal-credential');
    }

    private function request(): AgentRunRequest
    {
        return new AgentRunRequest('content_script_writer', self::SCHOOL, [], initiatedBy: self::ACTOR);
    }

    private function runRow(array $replace = []): array
    {
        return array_replace([
            'task_id' => self::TASK, 'status' => 'completed', 'awaiting_confirmation' => false,
            'cancellable' => false, 'attested' => true, 'output' => null,
            'provenance' => ['agent_code' => 'content_script_writer', 'prompt_hash' => str_repeat('a', 64),
                'summary' => ['agent_code' => 'content_script_writer', 'model' => 'owner-model']],
        ], $replace);
    }

    private function reply(array $data, int $http = 200, string $status = 'done'): void
    {
        $this->http->append(static function ($request) use ($data, $http, $status): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

            return new Response($http, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $body['operation_id'], 'status' => $status, 'revision' => null, 'data' => $data,
            ], JSON_THROW_ON_ERROR));
        });
    }

    private function attempts(): array
    {
        return [
            'runs.request' => [fn ($client) => $client->run($this->request())],
            'runs.read' => [
                fn ($client) => $client->status(self::TASK), fn ($client) => $client->output(self::TASK),
                fn ($client) => $client->isAwaitingConfirmation(self::TASK), fn ($client) => $client->isAttested(self::TASK),
                fn ($client) => $client->isCancellable(self::TASK), fn ($client) => $client->taskSummaries([self::TASK]),
                fn ($client) => $client->promptHashes([self::TASK]),
            ],
            'agents.read' => [fn ($client) => $client->agentCreditPrice('content_video_gen')],
        ];
    }

    private function bodies(): array
    {
        return array_map(static fn (array $call): array => json_decode((string) $call['request']->getBody(), true, flags: JSON_THROW_ON_ERROR), $this->history);
    }

    private function inSchool(callable $attempt): mixed
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL), $attempt);
    }

    private function unavailable(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            self::fail('An unauthorized, incomplete or unknown owner answer must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('ai', $error->owner);
            self::assertStringStartsWith('content.ai.', $error->operation);
            self::assertSame($reason, $error->reason);
        }
    }
}
