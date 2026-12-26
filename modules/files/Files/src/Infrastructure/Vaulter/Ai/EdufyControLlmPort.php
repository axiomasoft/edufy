<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use Closure;
use Edufy\Wire\Client\CallContext as WireCallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PersistentCurlTransport;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Files\Application\Ports\Ai\AiRunClientPort;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class EdufyControLlmPort implements AiRunClientPort, LlmPort
{
    public const string AGENT_CODE = 'vaulter_document_assistant';

    public const string AI_AUDIENCE = 'ai';

    public function __construct(
        private WireClient $aiWireClient,
        private VaulterAiTurnAttemptStore $attempts,
        private ActorCredentialProvider $credentials,
        private ?TurnAttemptIdentity $turnIdentity,
        private string $schoolId,
        private string $actorId,
        private string $serviceContext = 'school_lesson',
        private bool $emitServiceContext = false,
        private int $maxPollAttempts = 60,
        private int $pollIntervalMs = 250,
        private int $maxPagesPerPoll = 100,
    ) {}

    public static function wireClient(ContractCatalog $catalog): WireClient
    {
        $url = getenv('FILES_WIRE_AI_URL') ?: config('files.wire.owners.ai.base_url');
        $secret = getenv('FILES_WIRE_AI_CREDENTIAL') ?: config('files.wire.owners.ai.credential');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw OfficeException::temporarilyUnavailable('ai.unavailable');
        }
        $endpoint = new OwnerEndpoint('files', 'ai', $url, $secret, ! app()->environment('production'));
        $http = PersistentCurlTransport::createClient(['on_stats' => static function (TransferStats $stats) {
            $response = $stats->getResponse();
            if ($response !== null && str_ends_with($stats->getEffectiveUri()->getPath(), '/run-events/read')) {
                self::assertEventCursor($response);
            }
        }]);

        return new WireClient($catalog, $endpoint, http: $http);
    }

    /** A closed-schema violation discards the reply body in WireResult. Preserve this specific pagination diagnostic. */
    public static function assertEventCursor(ResponseInterface $response): void
    {
        if ($response->getStatusCode() === 200) {
            $body = json_decode((string) $response->getBody());
            if (($body->data->result->next_cursor ?? null) === '') {
                throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function requestRun(
        string $schoolId,
        string $operationId,
        array $payload,
        #[SensitiveParameter] string $actorCredential,
        string $reason,
    ): WireResult {
        $requestContext = new WireCallContext(
            operationId: $operationId,
            correlationId: $operationId,
            scope: [
                'type' => 'school',
                'owner' => 'ai',
                'id' => $schoolId,
                'purpose' => 'runs.request',
            ],
            actorCredential: $actorCredential,
            reason: $reason,
        );

        return $this->aiWireClient->call(
            operationId: 'ai.runs.request',
            payload: $payload,
            context: $requestContext,
        );
    }

    public function readRunEvents(
        string $schoolId,
        string $taskId,
        string $runId,
        int $afterSeq,
        ?string $cursor,
        int $limit,
        #[SensitiveParameter] string $actorCredential,
    ): WireResult {
        $pollOpId = WireCallContext::uuid();

        return $this->aiWireClient->call(
            operationId: 'ai.runs.events.read',
            payload: [
                'task_id' => $taskId,
                'run_id' => $runId,
                'after_seq' => $afterSeq,
                'cursor' => $cursor,
                'limit' => $limit,
            ],
            context: new WireCallContext(
                operationId: $pollOpId,
                correlationId: $pollOpId,
                scope: [
                    'type' => 'school',
                    'owner' => 'ai',
                    'id' => $schoolId,
                    'purpose' => 'runs.events.read',
                ],
                actorCredential: $actorCredential,
            ),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     */
    public function computeFullInputDigest(array $messages, array $tools, HostProfile $profile): string
    {
        $canonicalPayload = self::canonicalize([
            'tenant_id' => $this->turnIdentity->tenantId,
            'school_id' => $this->schoolId,
            'actor_id' => $this->actorId,
            'service_context' => $this->serviceContext,
            'emit_service_context' => $this->emitServiceContext,
            'profile' => $profile->name,
            'revision' => $profile->revision,
            'executor' => $profile->executor,
            'max_tokens' => $profile->maxTokens,
            'max_cost_micros' => $profile->maxCostMicros,
            'input_cost_micros_per_million' => $profile->inputCostMicrosPerMillion,
            'output_cost_micros_per_million' => $profile->outputCostMicrosPerMillion,
            'messages' => $messages,
            'tools' => $tools,
        ]);

        return hash(
            'sha256',
            json_encode($canonicalPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     * @return array{request: array<string, mixed>}
     */
    public function buildRunRequestPayload(
        array $messages,
        array $tools,
        HostProfile $profile,
        string $fullInputDigest,
    ): array {
        $request = [
            'agent_code' => self::AGENT_CODE,
            'school_id' => $this->schoolId,
            'initiated_by' => $this->actorId,
            'input' => [
                'run_id' => $this->turnIdentity->runId,
                'source_event_id' => $this->turnIdentity->sourceEventId,
                'turn_seq' => $this->turnIdentity->turnSeq,
                'input_digest' => $fullInputDigest,
                'profile' => $profile->name,
                'policy_revision' => $profile->revision,
                'messages' => $messages,
                'tools' => (object) $tools,
                'max_tokens' => $profile->maxTokens,
                'max_cost_micros' => $profile->maxCostMicros,
                'input_cost_micros_per_million' => $profile->inputCostMicrosPerMillion,
                'output_cost_micros_per_million' => $profile->outputCostMicrosPerMillion,
            ],
        ];

        if ($this->emitServiceContext) {
            $request['service_context'] = $this->serviceContext;
        }

        return ['request' => $request];
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     * @param  Closure(): bool  $cancelled
     * @return iterable<array<string, mixed>>
     */
    public function stream(array $messages, array $tools, HostProfile $profile, Closure $cancelled): iterable
    {
        if ($cancelled()) {
            yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

            return;
        }

        if ($this->turnIdentity === null) {
            throw OfficeException::preconditionFailed('vaulter_ai.missing_turn_seq');
        }
        $fullInputDigest = $this->computeFullInputDigest($messages, $tools, $profile);
        $storedAttempt = $this->attempts->reserveOrVerify($this->turnIdentity, $fullInputDigest);
        if (! hash_equals($storedAttempt->inputDigest, $fullInputDigest)) {
            throw new TurnRetryInputConflictException(
                sprintf('Turn retry input digest conflict for %s', $this->turnIdentity->key()),
            );
        }

        $taskId = $storedAttempt->taskId;
        if ($taskId === null) {
            $requestCredential = $this->credentials->forRun(
                tenantId: $this->turnIdentity->tenantId,
                runId: $this->turnIdentity->runId,
                schoolId: $this->schoolId,
                actorId: $this->actorId,
                audience: self::AI_AUDIENCE,
                operation: 'ai.runs.request',
            );
            if ($requestCredential === '') {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
            }

            $startResult = $this->requestRun(
                schoolId: $this->schoolId,
                operationId: $storedAttempt->operationId,
                payload: $this->buildRunRequestPayload($messages, $tools, $profile, $fullInputDigest),
                actorCredential: $requestCredential,
                reason: 'vaulter_ai_profile:'.$profile->name,
            );

            if ($startResult->error?->value === 'contract_violation') {
                throw OfficeException::temporarilyUnavailable('ai.malformed_start_payload');
            }

            if (! $startResult->ok()) {
                if ($startResult->error?->value === 'forbidden') {
                    yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                    return;
                }
                if ($startResult->error?->value === 'invalid') {
                    yield ['type' => 'error', 'code' => ErrorCode::InvalidInput];

                    return;
                }

                throw OfficeException::temporarilyUnavailable('ai.runs_request_unavailable');
            }

            if (! is_array($startResult->data)) {
                throw OfficeException::temporarilyUnavailable('ai.malformed_start_payload');
            }

            $runHandle = $startResult->data['result'] ?? null;
            if (! is_array($runHandle) || ! is_string($runHandle['task_id'] ?? null) || $runHandle['task_id'] === '') {
                throw OfficeException::temporarilyUnavailable('ai.malformed_start_payload');
            }

            $taskId = $runHandle['task_id'];
            $this->attempts->rememberTaskId($this->turnIdentity, $fullInputDigest, $taskId);
        }

        $lastConsumedSeq = max(0, $storedAttempt->lastConsumedEventSeq);
        $lastUsageEventSeq = max(0, $storedAttempt->lastUsageEventSeq);
        $totalInputTokens = max(0, $storedAttempt->recordedInputTokens);
        $totalOutputTokens = max(0, $storedAttempt->recordedOutputTokens);
        $usageReceived = $lastUsageEventSeq > 0;
        $afterSeq = $lastConsumedSeq;

        $bufferedTools = [];

        for ($attempt = 0; $attempt < $this->maxPollAttempts; $attempt++) {
            $cursor = null;
            $pagesRead = 0;
            $sawAnyEventInPoll = false;
            $runStatus = 'running';
            $failureReason = null;
            $failedEventRetryable = false;

            do {
                if ($pagesRead >= $this->maxPagesPerPoll) {
                    throw OfficeException::temporarilyUnavailable('ai.events_pagination_limit_exceeded');
                }
                $pagesRead++;

                if ($cancelled()) {
                    yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                    return;
                }

                $pollCredential = $this->credentials->forRun(
                    tenantId: $this->turnIdentity->tenantId,
                    runId: $this->turnIdentity->runId,
                    schoolId: $this->schoolId,
                    actorId: $this->actorId,
                    audience: self::AI_AUDIENCE,
                    operation: 'ai.runs.events.read',
                );
                if ($pollCredential === '') {
                    throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
                }

                $eventsResult = $this->readRunEvents(
                    schoolId: $this->schoolId,
                    taskId: $taskId,
                    runId: $this->turnIdentity->runId,
                    afterSeq: $afterSeq,
                    cursor: $cursor,
                    limit: 100,
                    actorCredential: $pollCredential,
                );

                if ($eventsResult->error?->value === 'contract_violation') {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                }

                if (! $eventsResult->ok() || $eventsResult->pending()) {
                    if ($eventsResult->error?->value === 'forbidden') {
                        yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                        return;
                    }
                    if ($eventsResult->error?->value === 'invalid') {
                        yield ['type' => 'error', 'code' => ErrorCode::InvalidInput];

                        return;
                    }

                    throw OfficeException::temporarilyUnavailable('ai.events_poll_unavailable');
                }

                if (! is_array($eventsResult->data)) {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                }

                $body = $eventsResult->data['result'] ?? null;
                if (! is_array($body)) {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                }

                if (($body['task_id'] ?? null) !== $taskId) {
                    throw OfficeException::temporarilyUnavailable('ai.task_id_mismatch');
                }

                if (! array_key_exists('events', $body) || ! is_array($body['events'])) {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                }

                if (! array_key_exists('next_cursor', $body)) {
                    throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
                }
                $rawNextCursor = $body['next_cursor'];
                if ($rawNextCursor !== null && (! is_string($rawNextCursor) || $rawNextCursor === '')) {
                    throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
                }
                if ($rawNextCursor !== null && $rawNextCursor === $cursor) {
                    throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
                }
                $nextCursor = $rawNextCursor;

                foreach ($body['events'] as $event) {
                    if ($cancelled()) {
                        yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                        return;
                    }
                    if (
                        ! is_array($event)
                        || ! is_string($event['type'] ?? null)
                        || ! is_int($event['seq'] ?? null)
                        || $event['seq'] < 1
                    ) {
                        throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                    }

                    $eventSeq = $event['seq'];
                    if ($eventSeq <= $lastConsumedSeq) {

                        continue;
                    }

                    $sawAnyEventInPoll = true;
                    if ($eventSeq > $afterSeq) {
                        $afterSeq = $eventSeq;
                    }

                    $eventType = $event['type'];

                    if ($eventType === 'usage') {
                        $in = $event['input_tokens'] ?? $event['inputTokens'] ?? null;
                        $out = $event['output_tokens'] ?? $event['outputTokens'] ?? null;
                        $verified = $event['verified'] ?? false;
                        if (
                            ! is_int($in)
                            || $in < 0
                            || ! is_int($out)
                            || $out < 0
                            || $verified !== true
                        ) {
                            throw OfficeException::temporarilyUnavailable('ai.malformed_usage_event');
                        }

                        if ($eventSeq > $lastUsageEventSeq) {
                            $usageReceived = true;
                            $totalInputTokens += $in;
                            $totalOutputTokens += $out;
                            $lastUsageEventSeq = $eventSeq;

                            yield [
                                'type' => 'usage',
                                'actionKey' => $taskId.':usage:'.$eventSeq,
                                'inputTokens' => $in,
                                'outputTokens' => $out,
                            ];

                            if ($bufferedTools === []) {
                                $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                            }
                            $this->attempts->advanceConsumedEventSeq(
                                identity: $this->turnIdentity,
                                fullInputDigest: $fullInputDigest,
                                taskId: $taskId,
                                lastConsumedEventSeq: $lastConsumedSeq,
                                lastUsageEventSeq: $lastUsageEventSeq,
                                recordedInputTokens: $totalInputTokens,
                                recordedOutputTokens: $totalOutputTokens,
                            );
                        } else {
                            $usageReceived = true;
                        }

                        if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                            $bufferedTools = [];
                            yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                            return;
                        }

                        if ($bufferedTools !== []) {
                            foreach ($bufferedTools as $bufferedTool) {
                                yield [
                                    'type' => 'toolInputComplete',
                                    'tool' => $bufferedTool['tool'],
                                    'input' => $bufferedTool['input'],
                                    'providerToolCallId' => $bufferedTool['providerToolCallId'],
                                ];
                                $lastConsumedSeq = max($lastConsumedSeq, $bufferedTool['seq']);
                            }
                            $bufferedTools = [];
                            $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                            $this->attempts->advanceConsumedEventSeq(
                                identity: $this->turnIdentity,
                                fullInputDigest: $fullInputDigest,
                                taskId: $taskId,
                                lastConsumedEventSeq: $lastConsumedSeq,
                                lastUsageEventSeq: $lastUsageEventSeq,
                                recordedInputTokens: $totalInputTokens,
                                recordedOutputTokens: $totalOutputTokens,
                            );
                        }

                        continue;
                    }

                    if ($eventType === 'text_delta' || $eventType === 'textDelta') {
                        if (! is_string($event['text'] ?? null)) {
                            throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                        }
                        yield [
                            'type' => 'textDelta',
                            'text' => $event['text'],
                        ];
                        if ($bufferedTools === []) {
                            $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                            $this->attempts->advanceConsumedEventSeq(
                                identity: $this->turnIdentity,
                                fullInputDigest: $fullInputDigest,
                                taskId: $taskId,
                                lastConsumedEventSeq: $lastConsumedSeq,
                                lastUsageEventSeq: $lastUsageEventSeq,
                                recordedInputTokens: $totalInputTokens,
                                recordedOutputTokens: $totalOutputTokens,
                            );
                        }

                        continue;
                    }

                    if ($eventType === 'tool_call' || $eventType === 'toolInputComplete') {
                        $toolName = $event['tool'] ?? null;
                        if (! is_string($toolName) || $toolName === '') {
                            throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                        }
                        $rawToolInput = $event['input'] ?? '{}';
                        $encodedInput = is_string($rawToolInput)
                            ? $rawToolInput
                            : json_encode($rawToolInput, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        $normalizedTool = [
                            'seq' => $eventSeq,
                            'tool' => $toolName,
                            'input' => $encodedInput,
                            'providerToolCallId' => $taskId.':tool:'.$eventSeq,
                        ];

                        if (! $usageReceived) {
                            $bufferedTools[] = $normalizedTool;

                            continue;
                        }

                        if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                            $bufferedTools = [];
                            yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                            return;
                        }

                        yield [
                            'type' => 'toolInputComplete',
                            'tool' => $normalizedTool['tool'],
                            'input' => $normalizedTool['input'],
                            'providerToolCallId' => $normalizedTool['providerToolCallId'],
                        ];
                        $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                        $this->attempts->advanceConsumedEventSeq(
                            identity: $this->turnIdentity,
                            fullInputDigest: $fullInputDigest,
                            taskId: $taskId,
                            lastConsumedEventSeq: $lastConsumedSeq,
                            lastUsageEventSeq: $lastUsageEventSeq,
                            recordedInputTokens: $totalInputTokens,
                            recordedOutputTokens: $totalOutputTokens,
                        );

                        continue;
                    }

                    if ($eventType === 'failed') {
                        if (($event['retryable'] ?? false) === true) {
                            $failedEventRetryable = true;
                        }
                        if ($bufferedTools === []) {
                            $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                        }

                        continue;
                    }

                    if ($eventType === 'status' || $eventType === 'completed') {
                        if ($bufferedTools === [] && $eventType === 'status') {
                            $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                            $this->attempts->advanceConsumedEventSeq(
                                identity: $this->turnIdentity,
                                fullInputDigest: $fullInputDigest,
                                taskId: $taskId,
                                lastConsumedEventSeq: $lastConsumedSeq,
                                lastUsageEventSeq: $lastUsageEventSeq,
                                recordedInputTokens: $totalInputTokens,
                                recordedOutputTokens: $totalOutputTokens,
                            );
                        }

                        continue;
                    }

                    throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                }

                $runStatus = is_string($body['status'] ?? null) ? strtolower($body['status']) : 'running';
                $failureReason = is_string($body['error_code'] ?? null) ? $body['error_code'] : null;
                $cursor = $nextCursor;
            } while ($cursor !== null);

            if ($runStatus === 'completed') {
                if (! $usageReceived) {

                    throw OfficeException::temporarilyUnavailable('ai.missing_verified_usage_event');
                }

                if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                    $bufferedTools = [];
                    yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                    return;
                }

                if ($bufferedTools !== []) {
                    foreach ($bufferedTools as $bufferedTool) {
                        yield [
                            'type' => 'toolInputComplete',
                            'tool' => $bufferedTool['tool'],
                            'input' => $bufferedTool['input'],
                            'providerToolCallId' => $bufferedTool['providerToolCallId'],
                        ];
                        $lastConsumedSeq = max($lastConsumedSeq, $bufferedTool['seq']);
                    }
                    $bufferedTools = [];
                }

                if ($afterSeq > $lastConsumedSeq) {
                    $lastConsumedSeq = $afterSeq;
                }
                $this->attempts->advanceConsumedEventSeq(
                    identity: $this->turnIdentity,
                    fullInputDigest: $fullInputDigest,
                    taskId: $taskId,
                    lastConsumedEventSeq: $lastConsumedSeq,
                    lastUsageEventSeq: $lastUsageEventSeq,
                    recordedInputTokens: $totalInputTokens,
                    recordedOutputTokens: $totalOutputTokens,
                );

                yield ['type' => 'finish'];

                return;
            }

            if (in_array($runStatus, ['failed', 'cancelled', 'rejected'], true)) {
                if (
                    $runStatus === 'failed'
                    && ($failedEventRetryable || in_array($failureReason, ['provider_unavailable', 'timeout', 'temporarily_unavailable'], true))
                ) {
                    throw OfficeException::temporarilyUnavailable('ai.run_failed_retryable');
                }

                $code = match ($failureReason) {
                    'budget_exceeded', 'quota_exceeded', 'rate_limited' => ErrorCode::LimitExceeded,
                    'invalid' => ErrorCode::InvalidInput,
                    default => ErrorCode::PreconditionFailed,
                };
                yield ['type' => 'error', 'code' => $code];

                return;
            }

            if (! $sawAnyEventInPoll && $this->pollIntervalMs > 0) {
                usleep($this->pollIntervalMs * 1000);
            }
        }

        throw OfficeException::temporarilyUnavailable('ai.events_poll_timeout');
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonicalize(...), $value);
    }
}
