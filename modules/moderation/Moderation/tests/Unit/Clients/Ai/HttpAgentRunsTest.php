<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit\Clients\Ai;

use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Infrastructure\Clients\Ai\HttpAgentRuns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real WireClient and owner schemas over a scripted transport; no owner integration or cutover claim. */
final class HttpAgentRunsTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const TASK = '01920000-0000-7000-8000-000000000002';

    private const OTHER = '01920000-0000-7000-8000-000000000003';

    private const OPERATION = '01920000-0000-7000-8000-000000000004';

    private MockHandler $http;

    private WireClient $wire;

    private TenantContextResolver $tenant;

    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        for ($root = __DIR__; ! is_dir($root.'/contracts/_shared'); $root = dirname($root)) {
            if ($root === dirname($root)) {
                throw new LogicException('contracts not found');
            }
        }
        $this->http = new MockHandler;
        $stack = HandlerStack::create($this->http);
        $stack->push(Middleware::history($this->history));
        $this->wire = new WireClient(new ContractCatalog($root.'/contracts'),
            new OwnerEndpoint('moderation', 'ai', 'https://ai.invalid', str_repeat('s', 32), testing: true),
            http: new Client(['handler' => $stack]));
        $this->tenant = new TenantContextResolver;
    }

    protected function tearDown(): void
    {
        WireClient::refuseInsideTransaction(null);
        parent::tearDown();
    }

    public function test_request_maps_all_fields_and_reconciliation_keeps_the_original_operation_and_input(): void
    {
        $client = $this->adapter('runs.request');
        $request = new AgentRunRequest('moderation', self::SCHOOL, ['prompt' => 'Review this', 'surface' => 'comment'],
            'comment', self::OTHER, self::OTHER, self::OTHER, self::OTHER, self::OTHER, '12.3400');
        foreach ([false, true] as $reused) {
            $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'queued', 'reused' => $reused]], 202, 'pending');
            $handle = $this->inSchool(fn () => $client->run($request));
            self::assertSame(self::TASK, $handle->taskId);
            self::assertSame('queued', $handle->status);
            self::assertSame($reused, $handle->reused);
        }
        self::assertCount(2, $this->history);
        $body = $this->body(0);
        self::assertSame($body, $this->body(1));
        self::assertSame(self::OPERATION, $body['operation_id']);
        self::assertSame(self::OTHER, $body['correlation_id']);
        self::assertSame(self::TASK, $body['causation_id']);
        self::assertSame('ephemeral-actor-credential', $body['actor_credential']);
        self::assertSame($this->context('runs.request')->scope, $body['scope']);
        self::assertSame(7, $body['expected_revision']);
        self::assertSame('moderation review', $body['reason']);
        self::assertSame(['request' => [
            'agent_code' => 'moderation', 'school_id' => self::SCHOOL,
            'input' => ['prompt' => 'Review this', 'surface' => 'comment'],
            'subject_type' => 'comment', 'subject_id' => self::OTHER, 'student_id' => self::OTHER,
            'initiated_by' => self::OTHER, 'credit_account_id' => self::OTHER,
            'external_session_id' => self::OTHER, 'estimate' => '12.3400',
        ]], $body['payload']);
        self::assertSame('/internal/v1/runs/request', $this->history[0]['request']->getUri()->getPath());
        self::assertSame('Bearer '.str_repeat('s', 32), $this->history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_request_keeps_empty_input_nullable_fields_and_optional_reused(): void
    {
        $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'queued']], 202, 'pending');
        $handle = $this->inSchool(fn () => $this->invoke($this->adapter('runs.request'), 'run'));
        self::assertFalse($handle->reused);
        self::assertSame([], $this->body(0)['payload']['request']['input']);
        self::assertNull($this->body(0)['payload']['request']['initiated_by']);
        self::assertNull($this->body(0)['payload']['request']['estimate']);
    }

    public function test_reader_maps_fresh_status_output_and_flags_without_caching(): void
    {
        $client = $this->adapter('runs.read');
        foreach (['status' => ['status', 'awaiting_confirmation'], 'output' => ['output', ['verdict' => 'hold']],
            'isAwaitingConfirmation' => ['flags', true], 'isAttested' => ['flags', true], 'isCancellable' => ['flags', true]] as $method => [$include, $expected]) {
            $this->reply(['runs' => [$this->row()]]);
            self::assertSame($expected, $this->inSchool(fn () => $client->$method(self::TASK)));
            $index = count($this->history) - 1;
            self::assertSame(['task_ids' => [self::TASK], 'include' => [$include]], $this->body($index)['payload']);
            self::assertSame('/internal/v1/runs/read', $this->history[$index]['request']->getUri()->getPath());
            self::assertSame($this->context('runs.read')->scope, $this->body($index)['scope']);
        }
        foreach (['output' => null, 'isAwaitingConfirmation' => false, 'isAttested' => false, 'isCancellable' => false] as $method => $expected) {
            $this->reply(['runs' => [$this->row(['output' => null, 'awaiting_confirmation' => false, 'attested' => false, 'cancellable' => false])]]);
            self::assertSame($expected, $this->inSchool(fn () => $client->$method(self::TASK)));
        }
        self::assertCount(9, $this->history);
    }

    #[DataProvider('methods')]
    public function test_every_port_requires_current_school_actor_and_exact_owner_purpose_before_io(string $method, string $purpose): void
    {
        $scope = $this->context($purpose)->scope;
        foreach ([['owner' => 'school'], ['purpose' => 'runs.decide'], ['id' => self::OTHER],
            ['type' => 'platform', 'id' => null]] as $change) {
            $client = $this->adapter($purpose, new CallContext(self::OPERATION, self::OTHER, array_replace($scope, $change), 'actor'));
            $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($client, $method)), 'wire:forbidden:not_applied');
        }
        foreach ([null, '', '   '] as $credential) {
            $client = $this->adapter($purpose, new CallContext(self::OPERATION, self::OTHER, $scope, $credential));
            $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($client, $method)), 'wire:forbidden:not_applied');
        }
        $client = $this->adapter($purpose);
        foreach ([TenantKey::platform(), new TenantKey('school', self::OTHER), new TenantKey('person', self::OTHER), new TenantKey('club', self::OTHER)] as $key) {
            $this->unavailable(fn () => $this->tenant->runFor($key, fn () => $this->invoke($client, $method)), 'wire:forbidden:not_applied');
        }
        self::assertSame([], $this->history);
        $this->expectException(LogicException::class);
        $this->invoke($client, $method);
    }

    public function test_request_school_must_match_the_authorized_context_before_io(): void
    {
        $this->unavailable(fn () => $this->inSchool(fn () => $this->adapter('runs.request')->run(
            new AgentRunRequest('moderation', self::OTHER, []))), 'wire:forbidden:not_applied');
        self::assertSame([], $this->history);
    }

    public function test_request_rejects_done_malformed_or_uncorrelated_handles_as_unknown(): void
    {
        $client = $this->adapter('runs.request');
        foreach ([['task_id' => self::TASK, 'status' => 'queued'], ['task_id' => 'invalid', 'status' => 'queued'],
            ['task_id' => self::TASK, 'status' => ''], ['task_id' => self::TASK, 'status' => 'queued', 'reused' => 'yes']] as $n => $handle) {
            $this->reply(['result' => $handle], 202, $n === 0 ? 'done' : 'pending');
            $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($client, 'run')), 'wire:contract_violation:unknown');
        }
        $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'queued']], 202, 'pending', self::OTHER);
        $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($client, 'run')), 'wire:contract_violation:unknown');
        self::assertCount(5, $this->history);
    }

    public function test_reader_rejects_missing_duplicate_foreign_pending_and_malformed_answers_as_unknown(): void
    {
        $client = $this->adapter('runs.read');
        foreach ([[], [$this->row(), $this->row()], [$this->row(['task_id' => self::OTHER])],
            [$this->row(['attested' => 'yes'])], [$this->row(['output' => 'not-an-array'])], [$this->row(['status' => 'unknown'])]] as $rows) {
            $this->reply(['runs' => $rows]);
            $this->unavailable(fn () => $this->inSchool(fn () => $client->output(self::TASK)), 'wire:contract_violation:unknown');
        }
        $this->reply(['runs' => [$this->row()]], status: 'pending');
        $this->unavailable(fn () => $this->inSchool(fn () => $client->output(self::TASK)), 'wire:contract_violation:unknown');
        self::assertCount(7, $this->history);
    }

    #[DataProvider('methods')]
    public function test_failures_keep_owner_denial_and_unknown_without_retry_or_stale_success(string $method, string $purpose): void
    {
        $client = $this->adapter($purpose);
        if ($method === 'run') {
            $this->reply(['result' => ['task_id' => self::TASK, 'status' => 'queued']], 202, 'pending');
        } else {
            $this->reply(['runs' => [$this->row()]]);
        }
        $this->inSchool(fn () => $this->invoke($client, $method));
        foreach ([ErrorCode::Unauthenticated, ErrorCode::Forbidden, ErrorCode::NotFound, ErrorCode::Conflict,
            ErrorCode::StaleRevision, ErrorCode::IdempotencyConflict, ErrorCode::Unavailable] as $code) {
            $this->http->append(new Response($code->http(), [], json_encode([
                'operation_id' => self::OPERATION, 'correlation_id' => self::OTHER, 'code' => $code->value,
                'outcome' => 'not_applied', 'retryable' => $code->retryable(), 'details' => [],
            ], JSON_THROW_ON_ERROR)));
            $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($client, $method)), 'wire:'.$code->value.':not_applied');
        }
        $request = new Request('POST', 'https://ai.invalid');
        foreach ([[new ConnectException('connect failed', $request), 'wire:unavailable:not_applied'],
            [new RequestException('reply lost', $request), 'wire:timeout:unknown'],
            [new Response(502, [], 'gateway failure'), 'wire:unavailable:unknown'],
            [new Response($method === 'run' ? 202 : 200, [], 'malformed'), 'wire:contract_violation:unknown']] as [$reply, $reason]) {
            $this->http->append($reply);
            $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($client, $method)), $reason);
        }
        self::assertCount(12, $this->history);
        foreach (array_keys($this->history) as $index) {
            self::assertSame($this->body(0), $this->body($index));
        }
    }

    #[DataProvider('methods')]
    public function test_no_port_performs_http_while_the_chassis_reports_a_sql_transaction(string $method, string $purpose): void
    {
        WireClient::refuseInsideTransaction(static fn (): bool => true);
        $this->unavailable(fn () => $this->inSchool(fn () => $this->invoke($this->adapter($purpose), $method)), 'wire:unavailable:not_applied');
        self::assertSame([], $this->history);
    }

    public function test_invalid_task_identity_is_refused_before_http(): void
    {
        $this->unavailable(fn () => $this->inSchool(fn () => $this->adapter('runs.read')->status('invalid')), 'wire:invalid:not_applied');
        self::assertSame([], $this->history);
    }

    public static function methods(): iterable
    {
        yield 'run' => ['run', 'runs.request'];
        foreach (['status', 'output', 'isAwaitingConfirmation', 'isAttested', 'isCancellable'] as $method) {
            yield $method => [$method, 'runs.read'];
        }
    }

    private function adapter(string $purpose, ?CallContext $context = null): HttpAgentRuns
    {
        return new HttpAgentRuns($this->wire, $this->tenant, $context ?? $this->context($purpose));
    }

    private function context(string $purpose): CallContext
    {
        return new CallContext(self::OPERATION, self::OTHER,
            ['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => $purpose],
            'ephemeral-actor-credential', self::TASK, 7, 'moderation review');
    }

    private function inSchool(callable $attempt): mixed
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL), $attempt);
    }

    private function invoke(HttpAgentRuns $client, string $method): mixed
    {
        return $method === 'run' ? $client->run(new AgentRunRequest('moderation', self::SCHOOL, [])) : $client->$method(self::TASK);
    }

    private function unavailable(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            self::fail('Expected CapabilityUnavailable');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('ai', $error->owner);
            self::assertSame($reason, $error->reason);
        }
    }

    private function reply(array $data, int $http = 200, string $status = 'done', string $operation = self::OPERATION): void
    {
        $this->http->append(new Response($http, [], json_encode([
            'operation_id' => $operation, 'status' => $status, 'revision' => null, 'data' => $data,
        ], JSON_THROW_ON_ERROR)));
    }

    private function row(array $changes = []): array
    {
        return array_replace(['task_id' => self::TASK, 'status' => 'awaiting_confirmation',
            'awaiting_confirmation' => true, 'cancellable' => true, 'attested' => true,
            'output' => ['verdict' => 'hold'], 'provenance' => null], $changes);
    }

    private function body(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
