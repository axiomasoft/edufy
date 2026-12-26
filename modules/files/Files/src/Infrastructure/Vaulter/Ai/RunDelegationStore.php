<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use DateTimeImmutable;
use Files\Infrastructure\Vaulter\Gating\OfficeHttpContext;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Vaulter\Ai\Core\Contracts\RunContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Database\VaulterDatabase;

final readonly class RunDelegationRecord
{
    public function __construct(
        public string $delegationId,
        public string $tenantId,
        public string $runId,
        public string $schoolId,
        public string $actorId,
        public string $audience,
        public array $operations,
        #[SensitiveParameter] public string $actorCredential,
        public DateTimeImmutable $expiresAt,
        public DateTimeImmutable $mintedAt,
    ) {
        if (
            $delegationId === ''
            || $tenantId === ''
            || $runId === ''
            || $schoolId === ''
            || $actorId === ''
            || $audience === ''
            || $operations === []
            || $actorCredential === ''
        ) {
            throw new InvalidArgumentException('RunDelegationRecord requires non-empty delegation identifiers, operations and credential.');
        }
    }
}

interface RunDelegationStore
{
    public function put(RunDelegationRecord $record): RunDelegationRecord;

    public function find(string $tenantId, string $runId): ?RunDelegationRecord;

    public function delete(string $tenantId, string $runId): ?RunDelegationRecord;
}

final readonly class TurnAttemptIdentity
{
    public function __construct(
        public string $tenantId,
        public string $runId,
        public string $sourceEventId,
        public int $turnSeq,
    ) {
        if ($tenantId === '' || $runId === '' || $sourceEventId === '' || $turnSeq < 1) {
            throw new InvalidArgumentException('TurnAttemptIdentity requires non-empty tenantId, runId, sourceEventId and turnSeq >= 1.');
        }
    }

    public function key(): string
    {
        return sprintf('%s:%s:%s:%d', $this->tenantId, $this->runId, $this->sourceEventId, $this->turnSeq);
    }
}

final readonly class StoredTurnAttempt
{
    public function __construct(
        public string $operationId,
        public string $inputDigest,
        public ?string $taskId = null,
        public int $lastConsumedEventSeq = 0,
        public int $lastUsageEventSeq = 0,
        public int $recordedInputTokens = 0,
        public int $recordedOutputTokens = 0,
    ) {}
}

final class TurnRetryInputConflictException extends RuntimeException {}

interface VaulterAiTurnAttemptStore
{
    public function rememberContext(CallContext $context, string $runId): void;

    public function allocatedSeq(string $tenantId, string $runId, string $sourceEventId): int;

    public function allocateOrGetTurnSeq(string $tenantId, string $runId, string $sourceEventId): int;

    public function find(TurnAttemptIdentity $identity): ?StoredTurnAttempt;

    /**
     * @throws TurnRetryInputConflictException
     */
    public function reserveOrVerify(TurnAttemptIdentity $identity, string $fullInputDigest): StoredTurnAttempt;

    /**
     * @throws TurnRetryInputConflictException
     */
    public function rememberTaskId(TurnAttemptIdentity $identity, string $fullInputDigest, string $taskId): void;

    /**
     * @throws TurnRetryInputConflictException
     */
    public function advanceConsumedEventSeq(
        TurnAttemptIdentity $identity,
        string $fullInputDigest,
        string $taskId,
        int $lastConsumedEventSeq,
        int $lastUsageEventSeq = 0,
        int $recordedInputTokens = 0,
        int $recordedOutputTokens = 0,
    ): void;
}

final readonly class EncryptedRunDelegationStore implements RunDelegationStore
{
    public function __construct(private VaulterDatabase $database, private Encrypter $cipher) {}

    public function put(RunDelegationRecord $record): RunDelegationRecord
    {
        $data = (array) $record;
        $data['expiresAt'] = $record->expiresAt->format(DATE_ATOM);
        $data['mintedAt'] = $record->mintedAt->format(DATE_ATOM);
        $ciphertext = $this->cipher->encrypt(json_encode($data, JSON_THROW_ON_ERROR), false);

        return $this->database->transaction(function ($db) use ($record, $ciphertext) {
            $key = ['tenant_id' => $record->tenantId, 'run_id' => $record->runId];
            $rows = $db->table('v_ai_run_delegations');
            if ($rows->insertOrIgnore($key + ['encrypted_record' => $ciphertext]) === 1) {
                return $record;
            }
            $query = $rows->where($key);
            $stored = $this->decode($query->lockForUpdate()->value('encrypted_record'), $record->tenantId, $record->runId);
            if ($stored->actorId !== $record->actorId || $stored->schoolId !== $record->schoolId) {
                throw new RuntimeException('Conflicting run delegation scope.');
            }
            if ($stored->expiresAt > $record->mintedAt) {
                return $stored;
            }
            $query->update(['encrypted_record' => $ciphertext]);

            return $record;
        });
    }

    public function find(string $tenantId, string $runId): ?RunDelegationRecord
    {
        return $this->read($tenantId, $runId, false);
    }

    public function delete(string $tenantId, string $runId): ?RunDelegationRecord
    {
        return $this->read($tenantId, $runId, true);
    }

    private function read(string $tenantId, string $runId, bool $remove): ?RunDelegationRecord
    {
        return $this->database->transaction(function ($db) use ($tenantId, $runId, $remove) {
            $query = $db->table('v_ai_run_delegations')->where(['tenant_id' => $tenantId, 'run_id' => $runId]);
            $ciphertext = ($remove ? $query->lockForUpdate() : $query)->value('encrypted_record');
            if ($ciphertext === null) {
                return null;
            }
            $record = $this->decode($ciphertext, $tenantId, $runId);
            if ($remove) {
                $query->delete();
            }

            return $record;
        });
    }

    private function decode(string $ciphertext, string $tenantId, string $runId): RunDelegationRecord
    {
        $data = json_decode($this->cipher->decrypt($ciphertext, false), true, flags: JSON_THROW_ON_ERROR);
        if ($data['tenantId'] !== $tenantId || $data['runId'] !== $runId) {
            throw new RuntimeException('Delegation record scope mismatch.');
        }
        $data['expiresAt'] = new DateTimeImmutable($data['expiresAt']);
        $data['mintedAt'] = new DateTimeImmutable($data['mintedAt']);

        return new RunDelegationRecord(...$data);
    }
}

/** Cursor and input identity are committed under the same run-row lock. */
final readonly class DatabaseTurnAttempts implements RunContextResolver, VaulterAiTurnAttemptStore
{
    public function __construct(private VaulterDatabase $database) {}

    public function rememberContext(CallContext $context, string $runId): void
    {
        $fields = [
            'tenantId' => $context->tenantId, 'projectScope' => $context->projectScope,
            'effectiveSubject' => $context->effectiveSubject, 'profile' => $context->profile,
            'policyRevision' => $context->policyRevision, 'driveId' => $context->driveId,
        ];
        $this->database->transaction(fn ($db) => $db->table('v_ai_run_delegations')
            ->where(['tenant_id' => $context->tenantId, 'run_id' => $runId])
            ->update(['host_context' => json_encode($fields, JSON_THROW_ON_ERROR)]));
    }

    public function resolve(string $tenantId, string $runId): ?CallContext
    {
        $json = $this->database->transaction(fn ($db) => $db->table('v_ai_run_delegations')
            ->where(['tenant_id' => $tenantId, 'run_id' => $runId])->value('host_context'));
        if ($json !== null) {
            $fields = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $fields['actor'] = OfficeHttpContext::account($fields['effectiveSubject']);

            return new CallContext(...$fields);
        }
        // Queue redelivery after terminal cleanup still needs a context for the package's terminal-state check.
        $run = $this->database->transaction(fn ($db) => $db->table('v_ai_runs')->where(['tenant_id' => $tenantId, 'run_id' => $runId])
            ->whereIn('state', ['completed', 'rejected', 'cancelled'])->first(['project_scope', 'effective_subject', 'profile_revision']));

        return $run === null ? null : new CallContext($tenantId, $run->project_scope, $run->effective_subject,
            policyRevision: $run->profile_revision);
    }

    public function allocatedSeq(string $tenantId, string $runId, string $sourceEventId): int
    {
        return $this->withTurns($tenantId, $runId, static fn ($turns) => $turns[$sourceEventId]['seq']
            ?? throw OfficeException::preconditionFailed('vaulter_ai.missing_turn_seq'));
    }

    public function allocateOrGetTurnSeq(string $tenantId, string $runId, string $sourceEventId): int
    {
        return $this->withTurns($tenantId, $runId, static function (&$turns) use ($sourceEventId) {
            return $turns[$sourceEventId]['seq'] ??= count($turns) + 1;
        });
    }

    public function find(TurnAttemptIdentity $identity): ?StoredTurnAttempt
    {
        return $this->withTurns($identity->tenantId, $identity->runId, static function ($turns) use ($identity) {
            $row = $turns[$identity->sourceEventId] ?? [];

            return ($row['seq'] ?? null) === $identity->turnSeq && isset($row['attempt'])
                ? new StoredTurnAttempt(...$row['attempt']) : null;
        });
    }

    public function reserveOrVerify(TurnAttemptIdentity $identity, string $fullInputDigest): StoredTurnAttempt
    {
        return $this->changeAttempt($identity, $fullInputDigest, static fn ($row) => $row);
    }

    public function rememberTaskId(TurnAttemptIdentity $identity, string $fullInputDigest, string $taskId): void
    {
        $this->changeAttempt($identity, $fullInputDigest, static function ($row) use ($taskId) {
            if ($row['taskId'] !== null && $row['taskId'] !== $taskId) {
                throw new TurnRetryInputConflictException('AI task changed on retry.');
            }
            $row['taskId'] = $taskId;

            return $row;
        });
    }

    public function advanceConsumedEventSeq(TurnAttemptIdentity $identity, string $fullInputDigest, string $taskId,
        int $lastConsumedEventSeq, int $lastUsageEventSeq = 0, int $recordedInputTokens = 0, int $recordedOutputTokens = 0): void
    {
        $this->changeAttempt($identity, $fullInputDigest, static function ($row) use ($taskId, $lastConsumedEventSeq, $lastUsageEventSeq, $recordedInputTokens, $recordedOutputTokens) {
            if ($row['taskId'] !== $taskId) {
                throw new TurnRetryInputConflictException('AI task changed before cursor update.');
            }
            $row['lastConsumedEventSeq'] = max($row['lastConsumedEventSeq'], $lastConsumedEventSeq);
            if ($lastUsageEventSeq > $row['lastUsageEventSeq']) {
                $row['lastUsageEventSeq'] = $lastUsageEventSeq;
                $row['recordedInputTokens'] = $recordedInputTokens;
                $row['recordedOutputTokens'] = $recordedOutputTokens;
            }

            return $row;
        });
    }

    private function changeAttempt(TurnAttemptIdentity $identity, string $digest, \Closure $change): StoredTurnAttempt
    {
        return $this->withTurns($identity->tenantId, $identity->runId, static function (&$turns) use ($identity, $digest, $change) {
            $turn = &$turns[$identity->sourceEventId];
            if (($turn['seq'] ?? null) !== $identity->turnSeq) {
                throw new TurnRetryInputConflictException('Turn was not allocated for this source event.');
            }
            $row = $turn['attempt'] ?? (array) new StoredTurnAttempt((string) Str::uuid7(), $digest);
            if (! hash_equals($row['inputDigest'], $digest)) {
                throw new TurnRetryInputConflictException('Turn input changed on retry.');
            }
            $turn['attempt'] = $change($row);

            return new StoredTurnAttempt(...$turn['attempt']);
        });
    }

    private function withTurns(string $tenantId, string $runId, \Closure $action): mixed
    {
        return $this->database->transaction(static function ($db) use ($tenantId, $runId, $action) {
            $query = $db->table('v_ai_run_delegations')->where(['tenant_id' => $tenantId, 'run_id' => $runId]);
            $json = $query->lockForUpdate()->value('turns') ?? throw new RuntimeException('Missing run delegation.');
            $original = $turns = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $result = $action($turns);
            if ($turns !== $original) {
                $query->update(['turns' => json_encode((object) $turns, JSON_THROW_ON_ERROR)]);
            }

            return $result;
        });
    }
}
