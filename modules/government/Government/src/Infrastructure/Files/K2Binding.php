<?php

declare(strict_types=1);

namespace Government\Infrastructure\Files;

use Edufy\Kernel\Tenancy\TenantContext;
use Government\Contracts\PreparedFileBinding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDOException;
use Throwable;

/** Calls files.commit_binding_v1 on the open government connection. No attachment list and no files HTTP client. */
final readonly class K2Binding implements PreparedFileBinding
{
    public function stored(string $objectType, string $objectId, string $operationId, string $requestHash): ?string
    {
        $row = $this->scoped($objectType)->where('object_id', $objectId)->where('actor_role', $operationId)->orderByDesc('id')->first();
        if ($row instanceof K2ApprovalReceipt) {
            $payload = $this->payload($row);
            if (($payload['request_hash'] ?? '') === $requestHash) {
                return is_string($payload['result'] ?? null) ? $payload['result'] : 'approved';
            }
            if (($payload['operation_id'] ?? '') === $operationId) {
                throw new LogicException('prepared operation was used by another command');
            }
        }
        $other = $this->scoped($objectType)->where('actor_role', $operationId)->orderByDesc('id')->first();
        if ($other instanceof K2ApprovalReceipt && (string) $other->getAttribute('object_id') !== $objectId) {
            throw new LogicException('prepared operation belongs to another object');
        }

        return null;
    }

    public function commit(string $actorId, string $objectType, string $objectId, string $scopeType, ?string $scopeId, string $operationId, int $expectedRevision, string $requestHash): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('K2 binding requires the caller transaction.');
        }
        DB::select('select identity.assert_canonical_reference_v1(?::uuid)', [$actorId]);
        foreach ([
            'edufy.k2_actor' => $actorId,
            'edufy.k2_object_type' => $objectType,
            'edufy.k2_object_id' => $objectId,
            'edufy.k2_scope_type' => $scopeType,
            'edufy.k2_scope_id' => $scopeId ?? '',
            'edufy.k2_request_hash' => $requestHash,
        ] as $name => $value) {
            DB::select('select set_config(?, ?, true)', [$name, $value]);
        }
        DB::select('select files.commit_binding_v1(?::uuid, ?::integer)', [$operationId, $expectedRevision]);
        $receipt = new K2ApprovalReceipt;
        $receipt->forceFill([
            'actor_id' => $actorId,
            'actor_role' => $operationId,
            'action' => 'k2.approval',
            'access_kind' => 'write',
            'object_type' => $objectType,
            'object_id' => $objectId,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'school_id' => app(TenantContext::class)->key()->storedId(),
            'payload' => json_encode([
                'request_hash' => $requestHash,
                'operation_id' => $operationId,
                'object_id' => $objectId,
                'result' => 'approved',
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ])->save();
    }

    /** @param callable(): mixed $command */
    public function retry(callable $command): mixed
    {
        $last = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return $command();
            } catch (Throwable $error) {
                $last = $error;
                if ($attempt === 3 || ! $this->retryable($error)) {
                    throw $error;
                }
            }
        }

        throw $last instanceof Throwable ? $last : new LogicException('K2 retry ended without a result.');
    }

    private function scoped(string $objectType): Builder
    {
        $schoolId = app(TenantContext::class)->key()->storedId();
        $query = K2ApprovalReceipt::query()->where('action', 'k2.approval')->where('object_type', $objectType);
        if ($schoolId === null) {
            return $query->whereNull('carrier_audit.school_id');
        }

        return $query->where('carrier_audit.school_id', $schoolId);
    }

    /** @return array<string, mixed> */
    private function payload(K2ApprovalReceipt $row): array
    {
        $payload = $row->getAttribute('payload');
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($payload) ? $payload : [];
    }

    private function retryable(Throwable $error): bool
    {
        $codes = [];
        $current = $error;
        while ($current instanceof Throwable) {
            if ($current instanceof QueryException || $current instanceof PDOException) {
                $codes[] = (string) ($current->errorInfo[0] ?? '');
                $codes[] = (string) $current->getCode();
            }
            $current = $current->getPrevious();
        }

        return array_intersect($codes, ['55P03', '40P01', '40001']) !== [];
    }
}

/** Local idempotency row on the caller carrier_audit. Not a files table. */
final class K2ApprovalReceipt extends Model
{
    protected $table = 'carrier_audit';

    public $timestamps = false;

    protected $guarded = [];
}
