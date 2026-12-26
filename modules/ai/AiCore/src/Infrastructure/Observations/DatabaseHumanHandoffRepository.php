<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Observations;

use AiCore\Contracts\Observations\HumanHandoffRepositoryPort;
use DomainException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class DatabaseHumanHandoffRepository implements HumanHandoffRepositoryPort
{
    private const CLAIM = <<<'SQL'
        UPDATE ai.ai_human_handoffs
        SET state = 'claimed',
            claimed_by_teacher_id = :teacher_id,
            claim_token = :new_claim_token,
            assignment_version = assignment_version + 1,
            claim_expires_at = now() + (:lease_seconds * interval '1 second'),
            updated_at = now()
        WHERE tenant_scope = :tenant_scope
          AND handoff_key = :handoff_key
          AND assignment_version = :expected_version
          AND (
              state = 'receiver_persisted'
              OR (state = 'claimed' AND claim_expires_at < now())
          )
        RETURNING assignment_version, claim_token
        SQL;

    public function __construct(
        private Connection $db,
        private Filesystem $storage,
        private Encrypter $cipher,
    ) {}

    public function prepare(array $record, string $actorId): void
    {
        $this->db->transaction(function () use ($record, $actorId): void {
            // PostgreSQL large objects have transactional creation and revocation. Only the OID is in the row.
            $ref = $this->db->scalar("SELECT lo_from_bytea(0, convert_to(?, 'UTF8'))", [
                $this->cipher->encrypt($record['summary']),
            ], false);
            $row = [
                'tenant_scope' => $record['tenant_scope'],
                'handoff_key' => $record['handoff_key'],
                'session_id' => $record['session_id'],
                'student_id' => $record['student_id'],
                'source_conversation_ref' => $record['source_conversation_ref'],
                'recipient_id' => $record['recipient_id'],
                'purpose' => $record['purpose'],
                'content_ref' => (string) $ref,
                'source_revisions_json' => json_encode($record['source_revisions'], JSON_THROW_ON_ERROR),
                'confirmation_digest' => $record['confirmation_digest'],
                'state' => 'prepared',
                'assignment_version' => 1,
            ];
            $this->db->table('ai.ai_human_handoffs')->insert($row);
            $this->audit((object) $row, null, $actorId);
        });
    }

    public function find(string $tenantScope, string $handoffKey): array
    {
        $row = $this->row($tenantScope, $handoffKey)->first() ?? throw new DomainException('HANDOFF_NOT_FOUND');

        return $this->record($row);
    }

    public function transition(string $tenantScope, string $handoffKey, string $from, string $to, string $actorId, ?string $receiptId = null): array
    {
        $allowed = match ($from) {
            'prepared' => ['pending_dispatch', 'cancelled'],
            'pending_dispatch', 'delivery_unknown' => ['prepared', 'receiver_persisted', 'human_acknowledged', 'delivery_unknown'],
            'receiver_persisted', 'claimed' => ['human_acknowledged'],
            default => [],
        };
        if (! in_array($to, $allowed, true)) {
            throw new ConflictHttpException('handoff_state_conflict');
        }

        return $this->db->transaction(function () use ($tenantScope, $handoffKey, $from, $to, $actorId, $receiptId): array {
            $query = $this->row($tenantScope, $handoffKey);
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null || $row->state !== $from) {
                throw new ConflictHttpException('handoff_state_conflict');
            }
            $changes = ['state' => $to, 'receipt_id' => $receiptId ?? $row->receipt_id];
            if ($to === 'cancelled') {
                $this->revoke($row);
                $changes['content_ref'] = '';
            }

            return $this->change($query, $row, $changes, $actorId);
        });
    }

    public function claim(string $tenantScope, string $handoffKey, string $teacherId, int $expectedVersion, int $leaseSeconds): array
    {
        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException('A positive handoff lease is required.');
        }

        return $this->db->transaction(function () use ($tenantScope, $handoffKey, $teacherId, $expectedVersion, $leaseSeconds): array {
            $before = $this->row($tenantScope, $handoffKey)->lockForUpdate()->value('state');
            $claim = $this->db->selectOne(self::CLAIM, [
                'teacher_id' => $teacherId,
                'new_claim_token' => (string) Str::uuid(),
                'lease_seconds' => $leaseSeconds,
                'tenant_scope' => $tenantScope,
                'handoff_key' => $handoffKey,
                'expected_version' => $expectedVersion,
            ], false) ?? throw new ConflictHttpException('claim_lost');
            $this->audit((object) [
                'tenant_scope' => $tenantScope, 'handoff_key' => $handoffKey, 'state' => 'claimed',
                'assignment_version' => $claim->assignment_version, 'claim_token' => $claim->claim_token,
            ], $before, $teacherId);

            return ['assignment_version' => (int) $claim->assignment_version, 'claim_token' => $claim->claim_token];
        });
    }

    public function submitResponse(string $tenantScope, string $handoffKey, string $teacherId, string $claimToken, int $version, string $response): string
    {
        // Only a committed response_submitted row authorizes delivery of an encrypted draft.
        $id = (string) Str::uuid();
        $path = $this->draftPath($tenantScope, $handoffKey, $teacherId, $id);
        if (! $this->storage->put($path, $this->cipher->encrypt($response))) {
            throw new RuntimeException('Handoff draft could not be persisted.');
        }

        return $this->db->transaction(function () use ($tenantScope, $handoffKey, $teacherId, $claimToken, $version, $id): string {
            $updated = $this->db->update(<<<'SQL'
                UPDATE ai.ai_human_handoffs
                SET state = 'response_submitted', delivery_outbox_id = :id, updated_at = now()
                WHERE tenant_scope = :s AND handoff_key = :k
                  AND claim_token = :t AND assignment_version = :v AND state = 'claimed'
                  AND claimed_by_teacher_id = :teacher
                SQL, ['id' => $id, 's' => $tenantScope, 'k' => $handoffKey, 't' => $claimToken, 'v' => $version, 'teacher' => $teacherId]);
            if ($updated !== 1) {
                throw new ConflictHttpException('claim_lost', null, 0, ['X-Handoff-Draft' => $id]);
            }
            $this->audit($this->row($tenantScope, $handoffKey)->first(), 'claimed', $teacherId);

            return $id;
        });
    }

    public function withdraw(string $tenantScope, string $handoffKey, string $actorId): array
    {
        return $this->db->transaction(function () use ($tenantScope, $handoffKey, $actorId): array {
            $query = $this->row($tenantScope, $handoffKey);
            $row = (clone $query)->lockForUpdate()->first() ?? throw new DomainException('HANDOFF_NOT_FOUND');
            if (in_array($row->state, ['withdrawn', 'withdrawn_after_disclosure', 'cancelled'], true)) {
                return $this->record($row) + ['previous_state' => $row->state];
            }
            $disclosed = in_array($row->state, ['human_acknowledged', 'response_submitted', 'delivered'], true);
            $this->revoke($row);
            if ($row->delivery_outbox_id !== null) {
                $path = $this->draftPath($tenantScope, $handoffKey, $row->claimed_by_teacher_id, $row->delivery_outbox_id);
                $this->db->afterCommit(fn () => $this->storage->delete($path));
            }

            // Retain the key, confirmation, teacher and timestamps. Tombstone required identity columns.
            $nil = '00000000-0000-0000-0000-000000000000';

            return $this->change($query, $row, [
                'state' => $disclosed ? 'withdrawn_after_disclosure' : 'withdrawn',
                'withdrawn_at' => $this->db->raw('now()'),
                'content_ref' => '', 'source_revisions_json' => '{}', 'source_conversation_ref' => '',
                'session_id' => $nil, 'student_id' => $nil, 'recipient_id' => $nil, 'purpose' => '',
                'delivery_outbox_id' => null, 'receipt_id' => null, 'sla_snapshot_json' => null,
                'claim_token' => null, 'claim_expires_at' => null,
                'claimed_by_teacher_id' => $disclosed ? ($row->claimed_by_teacher_id ?? $row->recipient_id) : null,
            ], $actorId) + ['previous_state' => $row->state];
        });
    }

    private function row(string $scope, string $key): Builder
    {
        return $this->db->table('ai.ai_human_handoffs')->useWritePdo()
            ->where('tenant_scope', $scope)->where('handoff_key', $key);
    }

    private function draftPath(string $scope, string $key, string $teacher, string $id): string
    {
        return 'handoffs/'.hash('sha256', json_encode([$scope, $key, $teacher], JSON_THROW_ON_ERROR)).'/'.$id;
    }

    private function revoke(object $row): void
    {
        $this->db->scalar('SELECT lo_unlink(?)', [$row->content_ref], false);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function change(Builder $query, object $before, array $changes, string $actorId): array
    {
        $query->update($changes + ['updated_at' => $this->db->raw('now()')]);
        $after = $query->first();
        $this->audit($after, $before->state, $actorId);

        return $this->record($after);
    }

    /** @return array<string, mixed> */
    private function record(object $row): array
    {
        $summary = null;
        if ($row->content_ref !== '') {
            $summary = $this->cipher->decrypt($this->db->scalar(
                "SELECT convert_from(lo_get(?), 'UTF8')", [$row->content_ref], false,
            ));
        }
        [$kind, $id] = explode(':', $row->tenant_scope, 2);
        $record = (array) $row;
        unset($record['content_ref'], $record['source_revisions_json'], $record['claim_token']);

        return $record + [
            'context_kind' => $kind, 'school_id' => $kind === 'school' ? $id : null,
            'summary' => $summary, 'source_revisions' => json_decode($row->source_revisions_json, true, flags: JSON_THROW_ON_ERROR),
            'llm_invoked' => false, 'billing_captured' => false,
        ];
    }

    private function audit(object $row, ?string $from, string $actorId): void
    {
        $this->db->table('ai.ai_human_handoff_events')->insert([
            'event_id' => (string) Str::uuid(), 'tenant_scope' => $row->tenant_scope, 'handoff_key' => $row->handoff_key,
            'from_state' => $from, 'to_state' => $row->state, 'actor_id' => $actorId,
            'assignment_version' => $row->assignment_version, 'claim_token' => $row->claim_token ?? null,
        ]);
    }
}
