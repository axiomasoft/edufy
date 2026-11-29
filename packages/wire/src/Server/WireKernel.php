<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\Operation;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\WireException;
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
            throw new \InvalidArgumentException('credential store / handler registry belong to another owner');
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
        $json = json_decode($body, false);
        $envelope = json_decode($body, true);
        $operationId = is_array($envelope) && is_string($envelope['operation_id'] ?? null) && $this->isUuid($envelope['operation_id']) ? $envelope['operation_id'] : null;
        $correlationId = is_array($envelope) && is_string($envelope['correlation_id'] ?? null) && $this->isUuid($envelope['correlation_id']) ? $envelope['correlation_id'] : null;
        if (! is_array($envelope)) {
            return $this->error(ErrorCode::Invalid, null, null, [['pointer' => '', 'reason' => 'json.malformed']]);
        }
        $violations = $this->catalog->validator()->validate($json, $op->requestSchemaId);
        if ($violations !== []) {
            return $this->error(ErrorCode::Invalid, $operationId, $correlationId, $violations);
        }
        /** @var string $operationId */
        $hash = self::inputHash($op, $envelope);
        $handler = $this->handlers->handler($op->id);
        if ($handler === null) {
            return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
        }
        $request = new OperationRequest($op, $caller, $operationId, (string) $correlationId, $envelope['causation_id'] ?? null,
            $envelope['actor_credential'] ?? null, $envelope['scope'], $envelope['expected_revision'] ?? null, $envelope['reason'] ?? null,
            is_array($envelope['payload']) ? $envelope['payload'] : []);
        $binding = null;
        $stored = null;
        try {
            if ($op->isCommand()) {
                $binding = $this->handlers->authorizationBinding($request);
                if ($binding === null || $binding === '') {
                    return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
                }
                $stored = self::initialOutcome($this->registry, $request);
                if ($stored === null) {
                    $this->handlers->prepareCommand($request, $hash, $binding);
                } else {
                    $refusal = $this->replayRefusal($stored, $hash, $binding);
                    if ($refusal !== null) {
                        return $this->error($refusal, $operationId, $correlationId);
                    }
                    $this->handlers->observeReplay($request, $hash, $binding);
                }
            }
            $execute = fn (): WireResponse => $this->dispatch($op, $request, $hash, $binding, $handler, $stored !== null);

            return $op->isCommand() && $this->registry instanceof AtomicIdempotencyRegistry
                ? $this->registry->runCommand($caller->service, $operationId, $execute)
                : $execute();
        } catch (WireException $error) {
            return $this->error($error->error, $operationId, $correlationId, $error->details, $error->outcome, $error->retryAfterSeconds);
        } catch (Throwable $error) {
            $this->report('wire.handler_failed', ['operation' => $op->id, 'caller' => $caller->service, 'exception' => $error::class]);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
    }

    /** @param callable(OperationRequest): HandlerResult $handler */
    private function dispatch(Operation $op, OperationRequest $request, string $hash, ?string $binding, callable $handler, bool $observedReplay): WireResponse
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
                    $refusal = $this->replayRefusal($stored, $hash, $binding);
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
                $this->registry->remember($caller->service, $operationId, new StoredOutcome($hash, $response->status, $response->body, $binding), $op->retentionDays);
            }

            return $response;
        } catch (Throwable $e) {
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
            $this->registry->remember($caller->service, $operationId, new StoredOutcome($hash, $status, $body, $binding), $op->retentionDays);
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

    private function replayRefusal(StoredOutcome $stored, string $hash, string $binding): ?ErrorCode
    {
        if ($stored->authorizationBinding === null || ! hash_equals($stored->authorizationBinding, $binding)) {
            return ErrorCode::Forbidden;
        }

        return hash_equals($stored->inputHash, $hash) ? null : ErrorCode::IdempotencyConflict;
    }

    /** Input hash: operation + scope + payload + expected_revision; excludes tracing ids, reason and the short-lived actor credential. */
    public static function inputHash(Operation $op, array $envelope): string
    {
        $canonical = static function (mixed $v) use (&$canonical): mixed {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v);
                }

                return array_map($canonical, $v);
            }

            return $v;
        };

        return hash('sha256', (string) json_encode($canonical([
            'operation' => $op->id, 'scope' => $envelope['scope'] ?? null, 'payload' => $envelope['payload'] ?? null,
            'expected_revision' => $envelope['expected_revision'] ?? null,
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param list<array{pointer?: string, reason: string}> $details */
    private function error(ErrorCode $code, ?string $operationId, ?string $correlationId, array $details = [], ?Outcome $outcome = null, ?int $retryAfterSeconds = null): WireResponse
    {
        if ($code === ErrorCode::CommandInProgress) {
            $retryAfterSeconds ??= 1;
        }

        return new WireResponse((int) $code->http(), [
            'code' => $code->value, 'operation_id' => $operationId, 'correlation_id' => $correlationId,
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
