<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\Operation;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\WireException;
use InvalidArgumentException;
use JsonException;
use Throwable;
use WeakMap;

/**
 * Owner side of the wire, framework-agnostic: route by declared path → authenticate caller (401) → allowlist (403) → JSON +
 * request schema (422) → current owner result authorization → actor-bound command replay / 409 idempotency_conflict → bound handler
 * → response schema guard → success/error envelope. Errors never echo input values, credentials or exception messages.
 */
final class WireKernel
{
    /** @var (callable(string, array<string, mixed>): void)|null */
    private $reporter;

    /** @param (callable(string, array<string, mixed>): void)|null $reporter receives an event name + safe context (no payload/credential) */
    public function __construct(
        private readonly ContractCatalog $catalog,
        private readonly string $owner,
        private readonly CredentialStore $credentials,
        private readonly HandlerRegistry $handlers,
        private readonly IdempotencyRegistry $registry,
        ?callable $reporter = null,
    ) {
        if ($credentials->owner !== $owner || $handlers->owner !== $owner) {
            throw new InvalidArgumentException('credential store / handler registry belong to another owner');
        }
        $this->reporter = $reporter;
    }

    /** @param array<string, string> $headers lower-case names */
    public function handle(string $method, string $path, array $headers, string $body): WireResponse
    {
        $op = $this->catalog->byPath($this->owner, $path);
        if ($op === null || strtoupper($method) !== $op->method) {
            return $this->error(ErrorCode::NotFound, null, null);
        }
        $caller = $this->credentials->authenticate($headers['authorization'] ?? null);
        if ($caller === null) {
            return $this->error(ErrorCode::Unauthenticated, null, null);
        }
        if (! $caller->may($op->id)) {
            $this->report('wire.forbidden', ['operation' => $op->id, 'caller' => $caller->service]);

            return $this->error(ErrorCode::Forbidden, null, null);
        }
        $envelope = json_decode($body, true);
        $operationId = is_array($envelope) && is_string($envelope['operation_id'] ?? null) && $this->isUuid($envelope['operation_id']) ? $envelope['operation_id'] : null;
        $correlationId = is_array($envelope) && is_string($envelope['correlation_id'] ?? null) && $this->isUuid($envelope['correlation_id']) ? $envelope['correlation_id'] : null;
        try {
            $json = JsonCanonicalizer::parseStrict($body, $duplicatePointer);
        } catch (InvalidArgumentException) {
            return $this->error(ErrorCode::Invalid, $operationId, $correlationId, [['pointer' => $duplicatePointer, 'reason' => 'json.duplicate_key']]);
        } catch (JsonException) {
            return $this->error(ErrorCode::Invalid, $operationId, $correlationId, [['pointer' => '', 'reason' => 'json.malformed']]);
        }
        if (! is_array($envelope)) {
            return $this->error(ErrorCode::Invalid, null, null, [['pointer' => '', 'reason' => 'json.malformed']]);
        }
        $violations = $this->catalog->validator()->validate($json, $op->requestSchemaId);
        if ($violations !== []) {
            return $this->error(ErrorCode::Invalid, $operationId, $correlationId, $violations);
        }
        /** @var string $operationId */
        $fingerprint = InputFingerprint::forWireEnvelope($op->id, $json, $envelope);
        $handler = $this->handlers->handler($op->id);
        if ($handler === null) {
            return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
        }
        $request = new OperationRequest($op, $caller, $operationId, (string) $correlationId, $envelope['causation_id'] ?? null,
            $envelope['actor_credential'] ?? null, $envelope['scope'], $envelope['expected_revision'] ?? null, $envelope['reason'] ?? null,
            is_array($envelope['payload']) ? $envelope['payload'] : [], fingerprint: $fingerprint);
        try {
            return $this->handlers->inScope($request, fn () => $this->handleInScope($request, $fingerprint, $handler));
        } catch (WireException $error) {
            return $this->error($error->error, $operationId, $correlationId, $error->details, $error->outcome, $error->retryAfterSeconds);
        } catch (Throwable $error) {
            $this->report('wire.handler_failed', ['operation' => $op->id, 'caller' => $caller->service, 'exception' => $error::class]);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
    }

    /** @param callable(OperationRequest): HandlerResult $handler */
    private function handleInScope(OperationRequest $request, InputFingerprint $fingerprint, callable $handler): WireResponse
    {
        $correlationId = $request->correlationId;
        $op = $request->operation;
        $operationId = $request->operationId;
        $hash = $fingerprint->forStorage();
        $binding = null;
        $stored = null;
        if ($op->isCommand()) {
            $binding = $this->handlers->authorizationBinding($request);
            if ($binding === null || $binding === '') {
                return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
            }
            $stored = self::initialOutcome($this->registry, $request);
            if ($stored === null) {
                $this->handlers->prepareCommand($request, $hash, $binding);
            } else {
                $refusal = $this->replayRefusal($stored, $fingerprint, $binding);
                if ($refusal !== null) {
                    return $this->error($refusal, $operationId, $correlationId);
                }
                $this->handlers->observeReplay($request, $hash, $binding);
            }
        }
        $execute = fn (): WireResponse => $this->dispatch($op, $request, $fingerprint, $binding, $handler, $stored !== null);

        return $op->isCommand() && $this->registry instanceof AtomicIdempotencyRegistry
            ? $this->registry->runCommand($request->caller->service, $operationId, $execute)
            : $execute();
    }

    /** @param callable(OperationRequest): HandlerResult $handler */
    private function dispatch(Operation $op, OperationRequest $request, InputFingerprint $fingerprint, ?string $binding, callable $handler, bool $observedReplay): WireResponse
    {
        $operationId = $request->operationId;
        $correlationId = $request->correlationId;
        $caller = $request->caller;
        $ranHandler = false;
        try {
            if ($op->isCommand()) {
                if (! $this->handlers->revalidateCommand($request, $binding)) {
                    return $this->error(ErrorCode::Forbidden, $operationId, $correlationId);
                }
                $stored = $this->registry->find($caller->service, $operationId);
                if ($stored !== null) {
                    $refusal = $this->replayRefusal($stored, $fingerprint, $binding);
                    if ($refusal !== null) {
                        return $this->error($refusal, $operationId, $correlationId);
                    }

                    return new WireResponse($stored->status, $stored->body, ['Edufy-Idempotent-Replay' => 'true']);
                }
                if ($observedReplay) {
                    // Retention changed after observation. This request never prepared a fresh effect.
                    return $this->error(ErrorCode::NotFound, $operationId, $correlationId);
                }
            }
            $ranHandler = true;
            $result = $handler($request);
        } catch (WireException $e) {
            $response = $this->error($e->error, $operationId, $correlationId, $e->details, $e->outcome, $e->retryAfterSeconds);
            if ($ranHandler && $op->isCommand() && ! $e->error->retryable()) {
                $this->registry->remember($caller->service, $operationId, new StoredOutcome($fingerprint->forStorage(), $response->status, $response->body, $binding), $op->retentionDays);
            }

            return $response;
        } catch (RetryableTransactionException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($this->registry instanceof RetryableAtomicIdempotencyRegistry && $op->isCommand()
                && ($retryable = RetryableTransactionException::fromThrowable($e)) !== null) {
                throw $retryable;
            }
            $this->report('wire.handler_failed', ['operation' => $op->id, 'caller' => $caller->service, 'exception' => $e::class]);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
        $body = ['operation_id' => $operationId, 'status' => $result->status, 'revision' => $result->revision, 'data' => (object) $result->data];
        $status = $result->status === 'pending' ? 202 : 200;
        if ($status !== $op->successStatus
            || $this->catalog->validator()->validate(json_decode((string) json_encode($body), false), $op->responseSchemaId) !== []) {
            $this->report('wire.response_contract_violation', ['operation' => $op->id]);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
        $response = new WireResponse($status, $body);
        if ($op->isCommand()) {
            $this->registry->remember($caller->service, $operationId, new StoredOutcome($fingerprint->forStorage(), $status, $body, $binding), $op->retentionDays);
        }

        return $response;
    }

    /**
     * Share the initial receipt lookup with owners that observe replay during authorization.
     * Dispatch always reads the registry again under the command lock.
     */
    public static function initialOutcome(IdempotencyRegistry $registry, OperationRequest $request): ?StoredOutcome
    {
        /** @var WeakMap<OperationRequest, StoredOutcome|false> $snapshots */
        static $snapshots = new WeakMap;
        if (! isset($snapshots[$request])) {
            $snapshots[$request] = $registry->find($request->caller->service, $request->operationId) ?? false;
        }

        return $snapshots[$request] ?: null;
    }

    private function replayRefusal(StoredOutcome $stored, InputFingerprint $fingerprint, string $binding): ?ErrorCode
    {
        if ($stored->authorizationBinding === null || ! hash_equals($stored->authorizationBinding, $binding)) {
            return ErrorCode::Forbidden;
        }

        return $stored->matchesFingerprint($fingerprint) ? null : ErrorCode::IdempotencyConflict;
    }

    /** Historical v0 hash for callers with an associative envelope. handle() fingerprints the typed JSON. */
    public static function inputHash(Operation $op, array $envelope): string
    {
        return InputFingerprint::legacyHash($op->id, $envelope);
    }

    /** @param list<array{pointer?: string, reason: string}> $details */
    private function error(ErrorCode $code, ?string $operationId, ?string $correlationId, array $details = [], ?Outcome $outcome = null, ?int $retryAfterSeconds = null): WireResponse
    {
        $wireCode = $code;
        if ($code === ErrorCode::CommandInProgress) {
            $retryAfterSeconds ??= 1;
            $wireCode = ErrorCode::Conflict;
            array_unshift($details, ['reason' => $code->value]);
        }

        return new WireResponse((int) $code->http(), [
            'code' => $wireCode->value, 'operation_id' => $operationId, 'correlation_id' => $correlationId,
            'retryable' => $code->retryable(), 'outcome' => ($outcome ?? $code->defaultOutcome())->value, 'details' => array_slice($details, 0, 50),
        ], $retryAfterSeconds === null ? [] : ['Retry-After' => (string) max(1, $retryAfterSeconds)]);
    }

    private function isUuid(string $v): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $v) === 1;
    }

    /** @param array<string, mixed> $context */
    private function report(string $event, array $context): void
    {
        if ($this->reporter !== null) {
            ($this->reporter)($event, $context);
        }
    }
}
