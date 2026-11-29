<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Closure;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Owner-local PostgreSQL command outcomes. The injected SQL callbacks must use the same guarded connection as the transaction.
 * Register only handlers whose effects are local SQL; a transaction around a network handler is not this protocol.
 * Retention is a minimum: no automatic deletion can discard an unresolved owning obligation.
 */
final class PostgresIdempotencyRegistry implements AtomicIdempotencyRegistry
{
    private ?string $activeKey = null;

    /**
     * @param  Closure(string, array): array  $query
     * @param  Closure(): bool  $inTransaction
     * @param  Closure(callable): WireResponse  $transaction
     */
    public function __construct(private readonly Closure $query, private readonly Closure $inTransaction, private readonly Closure $transaction,
        private readonly string $table, private readonly string $owner, private readonly ?bool $failFastOnContention = null)
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $table) !== 1 || preg_match('/^[a-z][a-z0-9_]*$/D', $owner) !== 1) {
            throw new InvalidArgumentException('Command registry must use a local owner table.');
        }
    }

    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse
    {
        if ($this->activeKey !== null) {
            throw new LogicException('Nested wire commands require separate preparation.');
        }
        $this->activeKey = $caller."\0".$operationId;
        $rollbackResponse = null;
        try {
            return ($this->transaction)(function () use ($operation, &$rollbackResponse): WireResponse {
                if (! ($this->inTransaction)()) {
                    throw new LogicException('Command outcome and local effect require one transaction.');
                }
                $lockKey = hash('sha256', $this->owner."\0".$this->activeKey);
                self::acquireCommandLock($this->query, $lockKey, $this->failFastOnContention);
                $response = $operation();
                if ($response->status >= 500 || ($response->body['outcome'] ?? null) === 'unknown') {
                    $rollbackResponse = $response;
                    throw new LogicException('Unconfirmed local command response requires rollback.');
                }

                return $response;
            });
        } catch (Throwable $error) {
            if ($rollbackResponse !== null) {
                return $rollbackResponse;
            }
            throw $error;
        } finally {
            $this->activeKey = null;
        }
    }

    /**
     * Owner preparation can hold the same lock before its final command transaction.
     *
     * @param Closure(string, array): array $query
     */
    public static function acquireCommandLock(Closure $query, string $lockKey, ?bool $failFastOnContention = null): void
    {
        $failFast = $failFastOnContention ?? ! in_array(strtolower((string) getenv('WIRE_IDEMPOTENCY_FAIL_FAST')), ['0', 'false', 'off'], true);
        if ($failFast) {
            $rows = $query('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6051)) AS acquired', [$lockKey]);
            if (! in_array($rows[0]->acquired ?? false, [true, 't', 1, '1'], true)) {
                throw new WireException(ErrorCode::CommandInProgress, retryAfterSeconds: 1);
            }
        } else {
            $query('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [$lockKey]);
        }
    }

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        $rows = ($this->query)('SELECT input_hash, http_status, response_body, authorization_binding FROM "'.$this->table.'" WHERE caller_service = ? AND operation_id = ?::uuid', [$caller, $operationId]);
        /** @var object{input_hash: string, http_status: int|string, response_body: string, authorization_binding: string}|null $row */
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }
        $body = json_decode($row->response_body, false, flags: JSON_THROW_ON_ERROR);
        if (! is_object($body)) {
            throw new LogicException('Invalid owner command outcome.');
        }

        return new StoredOutcome($row->input_hash, (int) $row->http_status, (array) $body, $row->authorization_binding);
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        if ($this->activeKey !== $caller."\0".$operationId || ! ($this->inTransaction)()
            || $outcome->authorizationBinding === null || $retentionDays < 1) {
            throw new LogicException('Command outcome requires the active atomic command and retained authority binding.');
        }
        if (($outcome->body['code'] ?? null) === ErrorCode::CommandInProgress->value) {
            throw new LogicException('A command in progress has no terminal outcome.');
        }
        $written = ($this->query)('INSERT INTO "'.$this->table.'" (caller_service, operation_id, input_hash, authorization_binding, http_status, response_body, retain_until, created_at)
            VALUES (?, ?::uuid, ?, ?, ?, ?::jsonb, statement_timestamp() + CAST(? AS integer) * interval \'1 day\', statement_timestamp()) RETURNING operation_id', [$caller, $operationId, $outcome->inputHash, $outcome->authorizationBinding, $outcome->status,
            json_encode($outcome->body, JSON_THROW_ON_ERROR), $retentionDays]);
        if (count($written) !== 1) {
            throw new LogicException('Command outcome was not recorded.');
        }
    }
}
