<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Database\VaulterDatabase;

final readonly class LegalHoldLockService
{
    private const array ACCOUNTING_CATEGORIES = ['invoice', 'act', 'upd', 'credit_note', 'correction', 'accounting_primary', 'tax_register'];

    public function __construct(
        private VaulterDatabase $database,
        private EdufyVaulterTenantResolver $tenant,
        private int $configuredMinYears = 5,
    ) {}

    /** @return array{legal_hold_id: string, effective_hold_until: ?string, statutory_floor_until: string} */
    public function applyOrExtend(
        string $tenantId,
        string $driveId,
        string $targetKind,
        string $targetId,
        string $reason,
        string $documentCategory,
        ?int $reportingYear,
        ?DateTimeImmutable $requestedUntil,
        string $appliedBy,
        string $operationId,
    ): array {
        if (! in_array($targetKind, ['drive', 'subtree', 'node', 'file', 'revision'], true)
            || ! in_array($reason, ['statutory_accounting_402fz', 'litigation_hold', 'regulatory_audit'], true)) {
            throw new UnprocessableEntityHttpException('invalid_legal_hold');
        }

        if (! Str::isUuid($driveId) || ! Str::isUuid($targetId) || ! Str::isUuid($operationId)
            || $appliedBy === '' || strlen($appliedBy) > 128) {
            throw new UnprocessableEntityHttpException('invalid_legal_hold_binding');
        }
        $tenantId = strtolower($tenantId);
        $driveId = strtolower($driveId);
        $targetId = strtolower($targetId);
        if ($this->tenant->current() !== $tenantId) {
            throw new NotFoundHttpException('drive_not_found');
        }
        if ($targetKind === 'drive' && $targetId !== $driveId) {
            throw new UnprocessableEntityHttpException('invalid_drive_hold_target');
        }
        $accounting = in_array($documentCategory, self::ACCOUNTING_CATEGORIES, true);
        if ((! $accounting && ! in_array($documentCategory, ['general', 'crm_contract'], true))
            || ($reason === 'statutory_accounting_402fz' && ! $accounting)
            || ($accounting && $reportingYear === null)
            || ($reportingYear !== null && ($reportingYear < 2000 || $reportingYear > 2200))) {
            throw new UnprocessableEntityHttpException('invalid_legal_hold_retention');
        }

        $binding = [
            'tenant_id' => $tenantId,
            'drive_id' => $driveId,
            'target_kind' => $targetKind,
            'target_id' => $targetId,
            'operation_id' => strtolower($operationId),
            'reason' => $reason,
            'document_category' => $documentCategory,
            'reporting_year' => $reportingYear,
            'requested_until' => $requestedUntil === null ? null : self::timestamp($requestedUntil),
            'applied_by' => $appliedBy,
        ];

        return $this->database->transaction(function () use ($binding, $accounting, $requestedUntil): array {
            if (($prior = $this->replay($binding)) !== null) {
                return $prior;
            }

            $this->lockLiveTarget($binding['tenant_id'], $binding['drive_id'], $binding['target_kind'], $binding['target_id']);
            $this->database->advisoryLock('files:legal-hold:'.$binding['operation_id']);
            if (($prior = $this->replay($binding)) !== null) {
                return $prior;
            }

            $db = $this->database->connection();
            $now = new DateTimeImmutable($db->scalar('SELECT clock_timestamp()'));
            $floor = $accounting
                ? new DateTimeImmutable(sprintf('%04d-01-01T00:00:00Z', $binding['reporting_year'] + max(5, $this->configuredMinYears) + 1))
                : $now;
            $active = $db->table('att_legal_holds')
                ->where(array_intersect_key($binding, array_flip(['tenant_id', 'drive_id', 'target_kind', 'target_id'])))
                ->where('status', 'active')->orderBy('id')->lockForUpdate()
                ->get(['hold_until', 'statutory_floor_until']);
            $until = $requestedUntil;
            if ($until !== null && $until <= $now) {
                throw new UnprocessableEntityHttpException('files.legal_hold.until_in_past');
            }

            $longest = null;
            foreach ($active as $hold) {
                $floor = max($floor, new DateTimeImmutable($hold->statutory_floor_until));
                if ($hold->hold_until === null) {
                    $until = null;
                } else {
                    $longest = max($longest ?? $now, new DateTimeImmutable($hold->hold_until));
                }
            }
            if ($requestedUntil !== null && $requestedUntil < $floor) {
                throw new ConflictHttpException('files.legal_hold.below_statutory_floor');
            }
            if ($until !== null && $longest !== null && $until < $longest) {
                throw new ConflictHttpException('files.legal_hold.shorten_requires_elevated_audit');
            }

            $row = $binding + [
                'id' => (string) Str::uuid7(),
                'status' => 'active',
                'statutory_floor_until' => self::timestamp($floor),
                'hold_until' => $until === null ? null : self::timestamp($until),
                'released_by' => null,
                'released_at' => null,
                'created_at' => self::timestamp($now),
                'updated_at' => self::timestamp($now),
            ];
            if ($db->table('att_legal_holds')->insertOrIgnore($row) !== 1) {
                throw new ConflictHttpException('files.legal_hold.operation_id_conflict');
            }

            return $this->result((object) $row);
        });
    }

    private function lockLiveTarget(string $tenantId, string $driveId, string $kind, string $targetId): void
    {
        if ($kind === 'drive' || $kind === 'subtree') {
            $this->database->lockAggregate('drives', $driveId);
        } else {
            $this->database->lockAggregateShared('drives', $driveId);
        }

        $db = $this->database->connection();
        $drive = $db->table('v_drives')->where(['id' => $driveId, 'tenant_id' => $tenantId])
            ->when($kind === 'drive', static fn ($query) => $query->lockForUpdate())->first(['status']);
        if ($drive === null) {
            throw new NotFoundHttpException('drive_not_found');
        }
        if ($drive->status === 'deleting') {
            throw new ConflictHttpException('drive_deleting');
        }
        if ($kind === 'drive') {
            return;
        }

        // Discover the parent coordinates, then validate the same chain under node → file → revision locks.
        $fileId = match ($kind) {
            'revision' => $db->table('v_file_revisions')->where(['id' => $targetId, 'tenant_id' => $tenantId])->value('file_id')
                ?? throw new NotFoundHttpException('revision_not_found'),
            'file' => $targetId,
            default => null,
        };
        $nodeId = $fileId === null ? $targetId
            : ($db->table('v_files')->where(['id' => $fileId, 'tenant_id' => $tenantId])->value('node_id')
                ?? throw new NotFoundHttpException('file_not_found'));

        $node = $db->table('v_nodes')->where(['id' => $nodeId, 'drive_id' => $driveId, 'tenant_id' => $tenantId])
            ->lockForUpdate()->first(['kind', 'trashed_at']);
        if ($node === null || $node->trashed_at !== null || ($kind === 'subtree' && $node->kind !== 'folder')) {
            throw new NotFoundHttpException('node_not_live');
        }
        if ($fileId !== null && $db->table('v_files')->where(['id' => $fileId, 'node_id' => $nodeId, 'tenant_id' => $tenantId])
            ->lockForUpdate()->first(['id']) === null) {
            throw new NotFoundHttpException('file_not_found');
        }
        if ($kind === 'revision' && $db->table('v_file_revisions')->where(['id' => $targetId, 'file_id' => $fileId, 'tenant_id' => $tenantId])
            ->lockForUpdate()->first(['id']) === null) {
            throw new NotFoundHttpException('revision_not_found');
        }
    }

    private function replay(array $binding): ?array
    {
        $row = $this->database->connection()->table('att_legal_holds')
            ->where('operation_id', $binding['operation_id'])->first();
        if ($row === null) {
            return null;
        }
        foreach ($binding as $column => $value) {
            $stored = $row->$column;
            if ($column === 'requested_until') {
                if ($stored === '-infinity') {
                    $stored = $row->hold_until ?? throw new ConflictHttpException('files.legal_hold.operation_id_conflict');
                }
                $stored = $stored === null ? null : self::timestamp(new DateTimeImmutable($stored));
            }
            if ($stored !== $value) {
                throw new ConflictHttpException('files.legal_hold.operation_id_conflict');
            }
        }

        return $this->result($row);
    }

    private function result(object $row): array
    {
        return [
            'legal_hold_id' => $row->id,
            'effective_hold_until' => $row->hold_until === null ? null : self::timestamp(new DateTimeImmutable($row->hold_until)),
            'statutory_floor_until' => self::timestamp(new DateTimeImmutable($row->statutory_floor_until)),
        ];
    }

    private static function timestamp(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
