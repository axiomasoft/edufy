<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\Operation;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\WireException;
use Throwable;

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
        $hash = $this->inputHash($op, $envelope);
        $handler = $this->handlers->handler($op->id);
        if ($handler === null) {
            return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
        }
        $request = new OperationRequest($op, $caller, $operationId, (string) $correlationId, $envelope['causation_id'] ?? null,
            $envelope['actor_credential'] ?? null, $envelope['scope'], $envelope['expected_revision'] ?? null, $envelope['reason'] ?? null,
            is_array($envelope['payload']) ? $envelope['payload'] : []);
        $binding = null;
        try {
            if ($op->isCommand()) {
                $binding = $this->handlers->authorizationBinding($request);
                if ($binding === null || $binding === '') {
                    return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
                }
                // The owner durably admits the exact operation before remote IO,
                // skipping IO for a retained outcome. Dispatch rechecks under lock.
                $this->handlers->prepareCommand($request, $hash, $binding);
            }
            $execute = fn (): WireResponse => $this->dispatch($op, $request, $hash, $binding, $handler);

            return $op->isCommand() && $this->registry instanceof AtomicIdempotencyRegistry
                ? $this->registry->runCommand($caller->service, $operationId, $execute)
                : $execute();
        } catch (WireException $error) {
            $this->reportWireFailure($op, $operationId, $error);

            return $this->error($error->error, $operationId, $correlationId, $error->details, $error->outcome);
        } catch (Throwable $error) {
            $this->report('wire.handler_failed', ['operation' => $op->id, 'caller' => $caller->service,
                'operation_id' => $this->isUuid($operationId) ? $operationId : null, 'failure' => 'unexpected_exception', ...$this->exceptionContext($error)]);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
    }

    /** @param callable(OperationRequest): HandlerResult $handler */
    private function dispatch(Operation $op, OperationRequest $request, string $hash, ?string $binding, callable $handler): WireResponse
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
                    if ($stored->authorizationBinding === null || ! hash_equals($stored->authorizationBinding, $binding)) {
                        return $this->error(ErrorCode::Forbidden, $operationId, $correlationId);
                    }
                    if (! hash_equals($stored->inputHash, $hash)) {
                        return $this->error(ErrorCode::IdempotencyConflict, $operationId, $correlationId);
                    }

                    return new WireResponse($stored->status, $stored->body, ['Edufy-Idempotent-Replay' => 'true']);
                }
            }
            $ranHandler = true;
            $result = $handler($request);
        } catch (WireException $e) {
            $this->reportWireFailure($op, $operationId, $e);
            $response = $this->error($e->error, $operationId, $correlationId, $e->details, $e->outcome);
            if ($ranHandler && $op->isCommand() && ! $e->error->retryable()) {
                $this->registry->remember($caller->service, $operationId, new StoredOutcome($hash, $response->status, $response->body, $binding), $op->retentionDays);
            }

            return $response;
        } catch (Throwable $e) {
            $this->report('wire.handler_failed', ['operation' => $op->id, 'caller' => $caller->service,
                'operation_id' => $this->isUuid($operationId) ? $operationId : null, 'failure' => 'unexpected_exception', ...$this->exceptionContext($e)]);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
        $body = ['operation_id' => $operationId, 'status' => $result->status, 'revision' => $result->revision, 'data' => (object) $result->data];
        $status = $result->status === 'pending' ? 202 : 200;
        if ($status !== $op->successStatus
            || $this->catalog->validator()->validate(json_decode((string) json_encode($body), false), $op->responseSchemaId) !== []) {
            $this->report('wire.response_contract_violation', ['operation' => $op->id,
                'operation_id' => $this->isUuid($operationId) ? $operationId : null, 'failure' => 'response_contract_violation']);

            return $this->error(ErrorCode::Unavailable, $operationId, $correlationId, [], $op->isCommand() ? Outcome::Unknown : Outcome::NotApplied);
        }
        $response = new WireResponse($status, $body);
        if ($op->isCommand()) {
            $this->registry->remember($caller->service, $operationId, new StoredOutcome($hash, $status, $body, $binding), $op->retentionDays);
        }

        return $response;
    }

    /** Input hash: operation + scope + payload + expected_revision; excludes tracing ids, reason and the short-lived actor credential. */
    public function inputHash(Operation $op, array $envelope): string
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
    private function error(ErrorCode $code, ?string $operationId, ?string $correlationId, array $details = [], ?Outcome $outcome = null): WireResponse
    {
        return new WireResponse((int) $code->http(), [
            'code' => $code->value, 'operation_id' => $operationId, 'correlation_id' => $correlationId,
            'retryable' => $code->retryable(), 'outcome' => ($outcome ?? $code->defaultOutcome())->value, 'details' => array_slice($details, 0, 50),
        ]);
    }

    private function isUuid(string $v): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $v) === 1;
    }

    private function reportWireFailure(Operation $op, string $operationId, WireException $error): void
    {
        if ($error->error->http() === 503) {
            $this->report('wire.handler_failed', ['operation' => $op->id,
                'operation_id' => $this->isUuid($operationId) ? $operationId : null, 'failure' => 'wire_503',
                'code' => $error->error->value, 'outcome' => ($error->outcome ?? $error->error->defaultOutcome())->value]);
        }
    }

    /** Only typed database errorInfo is eligible; messages, SQL, driver details and getCode() are never read. */
    private function exceptionContext(Throwable $error): array
    {
        $class = $error::class;
        $sqlstate = null;
        for ($cause = $error, $depth = 0; $cause !== null && $depth < 8; $cause = $cause->getPrevious(), $depth++) {
            if ($cause instanceof \PDOException || $cause instanceof \Illuminate\Database\QueryException) {
                $code = $cause->errorInfo[0] ?? null;
                if (is_string($code) && preg_match('/^[0-9A-Z]{5}$/D', $code) === 1) {
                    $sqlstate = $code;
                    break;
                }
            }
        }

        return ['exception' => strlen($class) <= 200 && preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $class) === 1 ? $class : null,
            'sqlstate' => $sqlstate];
    }

    /** @param array<string, mixed> $context */
    private function report(string $event, array $context): void
    {
        if ($this->reporter !== null) {
            try {
                ($this->reporter)($event, $context);
            } catch (Throwable) {
                // Failure reporting must never replace a wire response or re-run an effect.
            }
        }
    }
}
