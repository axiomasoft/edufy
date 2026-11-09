<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Journal\Application\Ports\Ai\AgentRunCancellation;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Infrastructure\Clients\Ai\HttpAgentRuns;
use Journal\Infrastructure\Clients\Files\HttpFilesArchiveAttachments;
use Journal\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Journal\Infrastructure\Clients\Files\HttpFilesHasAttachment;

function journalFilesContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/files')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(journalFilesContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'files', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/journal-files-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps an attach answer and fails closed before any owner SQL', function (): void {
    $this->double->plan([HttpFilesAttachFile::OPERATION => ['scenario' => 'success']]);
    $file = (new HttpFilesAttachFile($this->client, $this->context))->attach('01920000-0000-7000-8000-000000000001', 'note', '01920000-0000-7000-8000-000000000002');
    expect($file->id)->not->toBe('');

    $this->double->plan([HttpFilesAttachFile::OPERATION => ['scenario' => 'unavailable']]);
    expect(fn () => (new HttpFilesAttachFile($this->client, $this->context))->attach('01920000-0000-7000-8000-000000000001', 'note', '01920000-0000-7000-8000-000000000002'))
        ->toThrow(CapabilityUnavailable::class);
});

it('reads has-attachment and fails closed on reject, stale and timeout', function (string $scenario): void {
    $this->double->plan([HttpFilesHasAttachment::OPERATION => ['scenario' => $scenario, 'delay_ms' => 900]]);
    $reader = new HttpFilesHasAttachment(new WireClient($this->catalog, $this->double->endpoint(), ['default' => 0.3, 'connect' => 0.5]), $this->context);
    expect(fn () => $reader->hasAttachment('note', '01920000-0000-7000-8000-000000000002'))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'stale', 'timeout', 'unavailable']);

it('archives through the owner contract and fails closed when the call is not ok', function (): void {
    $this->double->plan([
        HttpFilesArchiveAttachments::ARCHIVE => ['scenario' => 'success', 'data' => []],
        HttpFilesArchiveAttachments::ARCHIVE_FILE => ['scenario' => 'success', 'data' => ['result' => true]],
        HttpFilesArchiveAttachments::RELEASE => ['scenario' => 'success', 'data' => ['result' => false]],
    ]);
    $archive = new HttpFilesArchiveAttachments($this->client, $this->context);
    $archive->archive('note', '01920000-0000-7000-8000-000000000002');
    expect($archive->archiveFileIfArchived('note', '01920000-0000-7000-8000-000000000002', '01920000-0000-7000-8000-000000000001'))->toBeTrue()
        ->and($archive->releaseExpired('note', '01920000-0000-7000-8000-000000000002'))->toBeFalse();

    $this->double->plan([HttpFilesArchiveAttachments::ARCHIVE => ['scenario' => 'reject']]);
    expect(fn () => $archive->archive('note', '01920000-0000-7000-8000-000000000002'))->toThrow(CapabilityUnavailable::class);
});

// Keep the new consumer checks in this registered wire-client test file while the shared ledger has another writer.
describe('AI consumer', function (): void {
    it('maps all task reads through runs read with the school scope and opaque actor credential', function (): void {
        $context = journalAiContext('runs.read');
        $row = journalAiRun();
        $history = [];
        $client = journalAiClient(array_fill(0, 5, journalAiReply($context, ['runs' => [$row]])), $history);
        $adapter = new HttpAgentRuns($client, $context);

        expect($adapter->status($row['task_id']))->toBe('awaiting_confirmation')
            ->and($adapter->output($row['task_id']))->toBe($row['output'])
            ->and($adapter->isAwaitingConfirmation($row['task_id']))->toBeTrue()
            ->and($adapter->isAttested($row['task_id']))->toBeFalse()
            ->and($adapter->isCancellable($row['task_id']))->toBeTrue()
            ->and($history)->toHaveCount(5);
        foreach ($history as $index => $exchange) {
            $request = $exchange['request'];
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            expect($request->getUri()->getPath())->toBe('/internal/v1/runs/read')
                ->and($body['scope'])->toBe($context->scope)
                ->and($body['actor_credential'])->toBe($context->actorCredential)
                ->and($body['payload'])->toBe(['task_ids' => [$row['task_id']], 'include' => [match ($index) {
                    0 => 'status', 1 => 'output', default => 'flags',
                }]]);
        }
    });

    it('preserves a successful null output without substituting an empty preview', function (): void {
        $context = journalAiContext('runs.read');
        $row = array_replace(journalAiRun(), ['output' => null]);
        $history = [];
        $adapter = new HttpAgentRuns(journalAiClient([journalAiReply($context, ['runs' => [$row]])], $history), $context);

        expect($adapter->output($row['task_id']))->toBeNull()->and($history)->toHaveCount(1);
    });

    it('maps named homework input and preserves the persisted request on replay', function (): void {
        $context = journalAiContext('runs.request');
        $task = journalAiRun()['task_id'];
        $history = [];
        $reply = journalAiReply($context, ['result' => ['task_id' => $task, 'status' => 'queued', 'reused' => true]], 202, 'pending');
        $client = journalAiClient([$reply, $reply->withHeader('Edufy-Idempotent-Replay', 'true')], $history);
        $adapter = new HttpAgentRuns($client, $context);
        $request = new AgentRunRequest('homework_check', $context->scope['id'], ['content_text' => 'answer', 'answers' => ['1' => '4']],
            subjectType: 'jrn_submissions', subjectId: $task, studentId: $task, initiatedBy: $task,
            externalSessionId: $task, estimate: '1.50', operationId: $context->operationId);
        $handle = $adapter->run($request);

        expect([$handle->taskId, $handle->status, $handle->reused])->toBe([$task, 'queued', true]);
        $body = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $expected = $context->envelope(['request' => [
            'agent_code' => 'homework_check', 'school_id' => $context->scope['id'], 'input' => $request->input,
            'subject_type' => 'jrn_submissions', 'subject_id' => $task, 'student_id' => $task, 'initiated_by' => $task,
            'credit_account_id' => null, 'external_session_id' => $task, 'estimate' => '1.50',
        ]], true);
        expect($body)->toBe(json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        $replay = (new HttpAgentRuns($client, $context))->run($request);
        expect([$replay->taskId, $replay->reused])->toBe([$task, true])
            ->and($history)->toHaveCount(2)
            ->and((string) $history[1]['request']->getBody())->toBe((string) $history[0]['request']->getBody());
    });

    it('denies a request whose durable operation differs from the granted context before IO', function (): void {
        $context = journalAiContext('runs.request');
        $history = [];
        $adapter = new HttpAgentRuns(journalAiClient([], $history), $context);
        $request = new AgentRunRequest('homework_check', $context->scope['id'], [], operationId: CallContext::uuid());

        expect(fn () => $adapter->run($request))->toThrow(CapabilityUnavailable::class, 'wire:forbidden:not_applied')
            ->and($history)->toBe([]);
    });

    it('maps confirm reject and cancel and preserves the same persisted command on replay', function (): void {
        $context = journalAiContext('runs.decide');
        $task = journalAiRun()['task_id'];
        foreach (['confirm' => 'completed', 'reject' => 'rejected', 'cancel' => 'cancelled'] as $decision => $status) {
            $history = [];
            $reply = journalAiReply($context, ['task_id' => $task, 'status' => $status]);
            $client = journalAiClient([$reply, $reply->withHeader('Edufy-Idempotent-Replay', 'true')], $history);
            foreach ([1, 2] as $attempt) {
                $adapter = new HttpAgentRuns($client, $context);
                $decision === 'reject' ? $adapter->reject($task, $task, 'teacher declined') : $adapter->$decision($task, $task);
            }
            $first = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $second = json_decode((string) $history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
            expect($history)->toHaveCount(2)
                ->and($history[0]['request']->getUri()->getPath())->toBe('/internal/v1/runs/decide')
                ->and($first)->toBe($second)
                ->and($first['operation_id'])->toBe($context->operationId)
                ->and($first['correlation_id'])->toBe($context->correlationId)
                ->and($first['causation_id'])->toBe($context->causationId)
                ->and($first['expected_revision'])->toBe($context->expectedRevision)
                ->and($first['reason'])->toBe($context->reason)
                ->and($first['actor_credential'])->toBe($context->actorCredential)
                ->and($first['payload'])->toBe(['task_id' => $task, 'decision' => $decision, 'actor_id' => $task,
                    'reason' => $decision === 'reject' ? 'teacher declined' : null]);
        }
    });

    it('denies missing actor school owner or purpose before IO and never invents a cancellation actor', function (): void {
        $task = journalAiRun()['task_id'];
        foreach ([
            journalAiContext('runs.read', credential: null),
            journalAiContext('runs.read', credential: ' '),
            journalAiContext('runs.read', ['type' => 'platform', 'id' => null]),
            journalAiContext('runs.read', ['owner' => 'school']),
            journalAiContext('runs.read', ['id' => null]),
            journalAiContext('runs.read', ['id' => 'bad-school']),
            journalAiContext('runs.decide'),
        ] as $context) {
            $history = [];
            $adapter = new HttpAgentRuns(journalAiClient([], $history), $context);
            expect(fn () => $adapter->isAttested($task))->toThrow(CapabilityUnavailable::class, 'wire:forbidden:not_applied')
                ->and($history)->toBe([]);
        }
        $history = [];
        $adapter = new HttpAgentRuns(journalAiClient([], $history), journalAiContext('runs.decide'));
        expect(fn () => $adapter->cancel($task))->toThrow(CapabilityUnavailable::class, 'wire:forbidden:not_applied')
            ->and(fn () => $adapter->reject($task, $task, ' '))->toThrow(CapabilityUnavailable::class, 'wire:invalid:not_applied')
            ->and($history)->toBe([]);
        $adapter = new HttpAgentRuns(journalAiClient([], $history), journalAiContext('runs.request'));
        expect(fn () => $adapter->run(new AgentRunRequest('homework_check', $task, [])))
            ->toThrow(CapabilityUnavailable::class, 'wire:forbidden:not_applied')
            ->and($history)->toBe([]);
    });

    it('keeps owner auth and idempotency errors and unknown outcomes as failures without retrying', function (): void {
        $context = journalAiContext('runs.decide');
        $task = journalAiRun()['task_id'];
        $request = new Request('POST', 'http://ai.invalid/internal/v1/runs/decide');
        $scenarios = [
            [new ConnectException('connection refused', $request), 'unavailable:not_applied'],
            [new RequestException('lost reply', $request), 'timeout:unknown'],
            [new Response(200, [], '{bad-json'), 'contract_violation:unknown'],
            [new Response(502, [], 'gateway'), 'unavailable:unknown'],
        ];
        foreach (['unauthenticated' => 401, 'forbidden' => 403, 'not_found' => 404, 'idempotency_conflict' => 409, 'unavailable' => 503] as $code => $http) {
            $scenarios[] = [new Response($http, [], json_encode([
                'code' => $code, 'operation_id' => $context->operationId, 'correlation_id' => $context->correlationId,
                'retryable' => false, 'outcome' => 'not_applied', 'details' => [],
            ], JSON_THROW_ON_ERROR)), $code.':not_applied'];
        }
        foreach ($scenarios as [$response, $reason]) {
            $history = [];
            $adapter = new HttpAgentRuns(journalAiClient([$response], $history), $context);
            expect(fn () => $adapter->confirm($task, $task))->toThrow(CapabilityUnavailable::class, 'wire:'.$reason)
                ->and($history)->toHaveCount(1);
        }
    });

    it('rejects missing foreign duplicate or pending reads instead of returning an attestation', function (): void {
        $context = journalAiContext('runs.read');
        $row = journalAiRun();
        foreach ([
            [[], 'done'],
            [[array_replace($row, ['task_id' => $context->scope['id']])], 'done'],
            [[$row, $row], 'done'],
            [[array_replace($row, ['attested' => 'yes'])], 'done'],
            [[$row], 'pending'],
        ] as [$rows, $status]) {
            $history = [];
            $adapter = new HttpAgentRuns(journalAiClient([journalAiReply($context, ['runs' => $rows], status: $status)], $history), $context);
            expect(fn () => $adapter->isAttested($row['task_id']))->toThrow(CapabilityUnavailable::class, 'wire:contract_violation:unknown')
                ->and($history)->toHaveCount(1);
        }
    });

    it('does not confirm a different task or treat an incomplete decision as committed', function (): void {
        $context = journalAiContext('runs.decide');
        $task = journalAiRun()['task_id'];
        foreach ([
            [['task_id' => $context->scope['id'], 'status' => 'completed'], 'done'],
            [['task_id' => $task, 'status' => 'awaiting_confirmation'], 'done'],
            [['task_id' => $task, 'status' => 'completed'], 'pending'],
        ] as [$data, $status]) {
            $history = [];
            $adapter = new HttpAgentRuns(journalAiClient([journalAiReply($context, $data, status: $status)], $history), $context);
            expect(fn () => $adapter->confirm($task, $task))->toThrow(CapabilityUnavailable::class, 'wire:contract_violation:unknown')
                ->and($history)->toHaveCount(1);
        }
    });

    it('refuses IO under a local transaction and keeps the existing unavailable bindings before cutover', function (): void {
        $context = journalAiContext('runs.decide');
        $history = [];
        $adapter = new HttpAgentRuns(journalAiClient([], $history), $context);
        $previousProbe = (new ReflectionProperty(WireClient::class, 'insideTransaction'))->getValue();
        WireClient::refuseInsideTransaction(static fn (): bool => true);
        try {
            expect(fn () => $adapter->confirm(journalAiRun()['task_id'], journalAiRun()['task_id']))
                ->toThrow(CapabilityUnavailable::class, 'wire:unavailable:not_applied')
                ->and($history)->toBe([]);
        } finally {
            WireClient::refuseInsideTransaction($previousProbe);
        }
        foreach ([AgentRunner::class, AgentTaskReader::class, TaskConfirmation::class, AgentRunCancellation::class] as $port) {
            expect(app($port))->not->toBeInstanceOf(HttpAgentRuns::class);
        }
    });
});

/** @param array<string, mixed> $scope */
function journalAiContext(string $purpose, array $scope = [], ?string $credential = 'opaque-actor-credential'): CallContext
{
    return new CallContext(CallContext::uuid(), CallContext::uuid(), array_replace([
        'type' => 'school', 'owner' => 'ai', 'id' => '01920000-0000-7000-8000-000000000001', 'purpose' => $purpose,
    ], $scope), $credential, CallContext::uuid(), $purpose === 'runs.request' ? null : 7, 'teacher request');
}

/** @param list<mixed> $queue */
function journalAiClient(array $queue, array &$history): WireClient
{
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));

    return new WireClient(new ContractCatalog(journalFilesContracts()),
        new OwnerEndpoint('school', 'ai', 'http://ai.invalid', str_repeat('a', 32), true),
        http: new Client(['handler' => $stack]));
}

/** @param array<string, mixed> $data */
function journalAiReply(CallContext $context, array $data, int $http = 200, string $status = 'done'): Response
{
    return new Response($http, ['Content-Type' => 'application/json'], json_encode([
        'operation_id' => $context->operationId, 'status' => $status, 'revision' => null, 'data' => $data,
    ], JSON_THROW_ON_ERROR));
}

/** @return array<string, mixed> */
function journalAiRun(): array
{
    return [
        'task_id' => '01920000-0000-7000-8000-000000000002', 'status' => 'awaiting_confirmation',
        'awaiting_confirmation' => true, 'cancellable' => true, 'attested' => false,
        'output' => ['preview' => ['ai_feedback' => 'review']], 'provenance' => null,
    ];
}
