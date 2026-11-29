<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use RuntimeException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException;

/**
 * Эталон P3.1 + P3.3 + P3.4 (Audit A2 #8, #16, #29, #30; Audit B2 #15; Audit A3 #4, #17):
 * 1) `StatutoryRetentionCalculator` — серверный маппинг публичного `document_category`
 *    (`invoice | act | upd | credit_note | correction` -> `accounting_primary`), нижний пол
 *    `minYears = max(5, $configuredMinYears)` (ст. 29 402-ФЗ) и исключительная верхняя граница
 *    `(reportingYear + minYears + 1)-01-01T00:00:00Z` с предикатом `clock_timestamp() < hold_until`.
 * 2) `ApplyLegalHoldService` — симметричный порядок блокировок с `TrashNodeAction` /
 *    `PurgeNodeAction` / `DeleteDriveAction` / `PurgeDriveStepAction::finish` / `DeleteFileRevisionAction`,
 *    строгая проверка `$targetId === $driveId` для `target_kind === 'drive'` и 1:1 соответствие
 *    DDL `att_legal_holds` (`id`, `tenant_id`, `drive_id`, `target_kind`, `target_id`, `operation_id`,
 *    `reason`, `status`, `document_category`, `reporting_year`, `statutory_floor_until`, `hold_until`,
 *    `applied_by`, `released_by`, `released_at`, `created_at`, `updated_at` — БЕЗ `ON DELETE RESTRICT`
 *    FK на `v_nodes`/`v_drives`!).
 * 3) `EdufyLegalHoldDeletionGuard` — единый транзакционный SPI
 *    `Vaulter\Drive\Contracts\Security\NodeDeletionGuard::assertDeletable(NodeDeletionCheck $check): void`,
 *    обрабатывающий все 5 операций (`trash_node`, `purge_node`, `delete_drive`, `purge_drive_finish`,
 *    `delete_file_revision`) с `ancestorNodeIds`, собранными под той же транзакционной блокировкой,
 *    а также очистку просроченных/отозванных `att_document_stream_grants` перед законным удалением ревизий.
 * 4) `StoreImmutableHandler::prepareCommand()` — вызывается `WireKernel` ДО `dispatch()`, поэтому
 *    ПЕРВЫМ делом проверяет `IdempotencyRegistry::find($caller, $operationId)`, сверяет
 *    `authorizationBinding` + `inputHash` и НЕМЕДЛЕННО завершается при наличии сохранённого исхода
 *    (пропуская проверку `v_upload_sessions.expires_at` (`ErrorCode::Invalid`, HTTP 422, non-retryable, `files.staged_upload_expired`) и блобовый I/O), чтобы ретрай
 *    закоммиченной staged-загрузки после истечения `expires_at` возвращал сохранённый `200` с
 *    заголовком `Edufy-Idempotent-Replay: true`!
 *
 * Единый строгий порядок блокировок в рамках VaulterDatabase::transaction():
 *   T(drive aggregate lock: EXCLUSIVE для delete_drive / purge_drive_finish / trash_node / purge_node /
 *                                         move_node / apply_legal_hold(drive|subtree),
 *                           SHARED    для delete_file_revision / apply_legal_hold(node|file|revision))
 *     -> D(v_drives FOR UPDATE — только delete_drive / purge_drive_finish / apply_legal_hold(drive))
 *     -> N(v_nodes FOR UPDATE ORDER BY id ASC)
 *     -> F(v_files FOR UPDATE ORDER BY id ASC)
 *     -> R(v_file_revisions FOR UPDATE ORDER BY id ASC)
 *     -> H(att_legal_holds FOR UPDATE / FOR SHARE ORDER BY id ASC)
 */
final readonly class StatutoryRetentionCalculator
{
    public const int STATUTORY_ACCOUNTING_MIN_YEARS = 5;

    private const array ACCOUNTING_PRIMARY_DOCUMENT_TYPES = [
        'invoice',
        'act',
        'upd',
        'credit_note',
        'correction',
        'accounting_primary',
    ];

    private int $minYears;

    public function __construct(int $configuredMinYears = self::STATUTORY_ACCOUNTING_MIN_YEARS)
    {
        // Законодательный пол ст. 29 402-ФЗ: конфигурация НИКОГДА не может опустить срок ниже 5 лет.
        $this->minYears = max(self::STATUTORY_ACCOUNTING_MIN_YEARS, $configuredMinYears);
    }

    /**
     * Серверный маппинг публичного `document_category` Wire-контракта в каноническую категорию хранения.
     */
    public function resolveRetentionCategory(string $documentCategory): string
    {
        return match (true) {
            in_array($documentCategory, self::ACCOUNTING_PRIMARY_DOCUMENT_TYPES, true) => 'accounting_primary',
            $documentCategory === 'tax_register' => 'tax_register',
            $documentCategory === 'crm_contract' => 'crm_contract',
            default => throw new InvalidArgumentException('Unsupported document_category: '.$documentCategory),
        };
    }

    /**
     * Вычисляет обязательный законодательный минимум хранения (UTC, исключительная верхняя граница!).
     *
     * По ст. 29 ч. 1 402-ФЗ первичные учётные документы (`invoice|act|upd|credit_note|correction` ->
     * `accounting_primary`) хранятся не менее 5 лет ПОСЛЕ отчётного года.
     * Исключительная верхняя граница = `(reportingYear + minYears + 1)-01-01T00:00:00Z`,
     * поэтому предикат `clock_timestamp() < hold_until` защищает ВСЮ последнюю секунду
     * `31 декабря 23:59:59.999999Z` пятого года (напр. reporting_year = 2026 -> `2032-01-01T00:00:00Z`).
     *
     * Для небухгалтерских категорий (`crm_contract`) возвращается `$now` (чтобы `statutory_floor_until`
     * в `att_legal_holds` всегда был `NOT NULL`, а срок определялся запрошенным или бессрочным hold).
     */
    public function statutoryFloor(
        string $documentCategory,
        ?int $reportingYear,
        DateTimeImmutable $now,
    ): DateTimeImmutable {
        $retentionCategory = $this->resolveRetentionCategory($documentCategory);

        if ($retentionCategory !== 'accounting_primary' && $retentionCategory !== 'tax_register') {
            return $now->setTimezone(new DateTimeZone('UTC'));
        }

        if ($reportingYear === null || $reportingYear < 2020 || $reportingYear > 2100) {
            throw new InvalidArgumentException('accounting_primary/tax_register requires a valid reporting_year (402-FZ Art. 29).');
        }

        return new DateTimeImmutable(
            sprintf('%04d-01-01T00:00:00Z', $reportingYear + $this->minYears + 1),
            new DateTimeZone('UTC'),
        );
    }

    /**
     * Возвращает эффективный срок действия hold (исключительная верхняя граница UTC или `null` = бессрочно):
     * - дата в прошлом (`<= $now`) отклоняется;
     * - `null` означает бессрочный hold (строго сильнее любой конечной даты);
     * - запрошенная дата НИКОГДА не может опустить срок ниже `statutoryFloor` или существующего активного hold.
     */
    public function resolveEffectiveUntil(
        ?DateTimeImmutable $requestedUntil,
        DateTimeImmutable $statutoryFloor,
        DateTimeImmutable $now,
        bool $allowShortenAboveFloor = false,
        ?DateTimeImmutable $existingEffectiveUntil = null,
        bool $existingWasIndefinite = false,
    ): ?DateTimeImmutable {
        if ($requestedUntil !== null && $requestedUntil <= $now) {
            throw new InvalidArgumentException('files.legal_hold.until_in_past');
        }

        if ($requestedUntil === null) {
            return null;
        }

        if ($requestedUntil < $statutoryFloor) {
            throw new InvalidArgumentException('files.legal_hold.below_statutory_floor');
        }

        if (! $allowShortenAboveFloor) {
            if ($existingWasIndefinite) {
                return null;
            }
            if ($existingEffectiveUntil !== null && $requestedUntil < $existingEffectiveUntil) {
                throw new InvalidArgumentException('files.legal_hold.shorten_requires_elevated_audit');
            }
        }

        return $requestedUntil->setTimezone(new DateTimeZone('UTC'));
    }
}

final readonly class ApplyLegalHoldService
{
    private const array TARGET_KINDS = ['drive', 'subtree', 'node', 'file', 'revision'];

    private const array REASONS = [
        'statutory_accounting_402fz',
        'litigation_hold',
        'regulatory_audit',
    ];

    public function __construct(
        private VaulterDatabase $database,
        private StatutoryRetentionCalculator $retention,
    ) {}

    /**
     * Атомарно накладывает или продлевает legal hold, используя симметричную с удалением блокировку
     * в рамках `VaulterDatabase::transaction()`.
     *
     * DDL таблицы `files.att_legal_holds` (1:1 соответствие колонкам ниже и `P3.3`, БЕЗ `ON DELETE RESTRICT`
     * FK на `v_drives`/`v_nodes`, чтобы исторические `released` holds переживали законный purge!):
     *   id uuid PRIMARY KEY DEFAULT uuidv7(),
     *   tenant_id uuid NOT NULL,
     *   drive_id uuid NOT NULL,
     *   target_kind varchar(16) NOT NULL CHECK (target_kind IN ('drive','subtree','node','file','revision')),
     *   target_id uuid NOT NULL,
     *   operation_id uuid NOT NULL UNIQUE,
     *   reason varchar(64) NOT NULL CHECK (reason IN ('statutory_accounting_402fz','litigation_hold','regulatory_audit')),
     *   status varchar(16) NOT NULL DEFAULT 'active' CHECK (status IN ('active','released')),
     *   document_category varchar(40) NOT NULL DEFAULT 'general',
     *   reporting_year smallint NULL CHECK (reporting_year IS NULL OR reporting_year BETWEEN 2000 AND 2200),
     *   statutory_floor_until timestamptz NOT NULL,
     *   hold_until timestamptz NULL,
     *   applied_by varchar(128) NOT NULL,
     *   released_by varchar(128) NULL,
     *   released_at timestamptz NULL,
     *   created_at timestamptz NOT NULL,
     *   updated_at timestamptz NOT NULL,
     *   CHECK (target_kind <> 'drive' OR target_id = drive_id),
     *   CHECK (hold_until IS NULL OR hold_until >= statutory_floor_until),
     *   CHECK ((status = 'released') = (released_at IS NOT NULL) AND (released_at IS NULL) = (released_by IS NULL))
     *
     * @return array{legal_hold_id: string, effective_hold_until: ?string, statutory_floor_until: string}
     */
    public function apply(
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
        if (! in_array($targetKind, self::TARGET_KINDS, true)) {
            throw new InvalidArgumentException('Unsupported legal hold target_kind: '.$targetKind);
        }

        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Unsupported legal hold reason: '.$reason);
        }

        // Закрывает Audit A2 #8: при постановке hold на drive проверяем тождественность target_id === drive_id.
        if ($targetKind === 'drive' && $targetId !== $driveId) {
            throw new InvalidArgumentException('files.legal_hold.drive_target_mismatch');
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $floor = $this->retention->statutoryFloor($documentCategory, $reportingYear, $now);

        return $this->database->transaction(function () use (
            $tenantId,
            $driveId,
            $targetKind,
            $targetId,
            $reason,
            $documentCategory,
            $reportingYear,
            $requestedUntil,
            $floor,
            $now,
            $appliedBy,
            $operationId,
        ): array {
            $conn = $this->database->connection();

            // Идемпотентный повтор по уникальному operation_id.
            $existingByOp = $conn->table('att_legal_holds')
                ->where('operation_id', $operationId)
                ->first([
                    'id',
                    'tenant_id',
                    'drive_id',
                    'target_kind',
                    'target_id',
                    'reason',
                    'document_category',
                    'reporting_year',
                    'hold_until',
                    'statutory_floor_until',
                ]);
            if ($existingByOp !== null) {
                $existingYear = $existingByOp->reporting_year !== null ? (int) $existingByOp->reporting_year : null;
                if ((string) $existingByOp->tenant_id !== $tenantId
                    || (string) $existingByOp->drive_id !== $driveId
                    || (string) $existingByOp->target_kind !== $targetKind
                    || (string) $existingByOp->target_id !== $targetId
                    || (string) $existingByOp->reason !== $reason
                    || (string) $existingByOp->document_category !== $documentCategory
                    || $existingYear !== $reportingYear) {
                    throw new RuntimeException('files.legal_hold.operation_id_conflict');
                }

                return [
                    'legal_hold_id' => (string) $existingByOp->id,
                    'effective_hold_until' => $existingByOp->hold_until !== null
                        ? (new DateTimeImmutable((string) $existingByOp->hold_until, new DateTimeZone('UTC')))->format(DateTimeImmutable::ATOM)
                        : null,
                    'statutory_floor_until' => (new DateTimeImmutable((string) $existingByOp->statutory_floor_until, new DateTimeZone('UTC')))->format(DateTimeImmutable::ATOM),
                ];
            }

            // ШАГ 1 (T): Захват агрегатной блокировки Drive в точном соответствии с порядком Vaulter Drive.
            if ($targetKind === 'drive' || $targetKind === 'subtree') {
                $this->database->lockAggregate('drives', $driveId);
            } else {
                $this->database->lockAggregateShared('drives', $driveId);
            }

            // ШАГ 2 (D -> N -> F -> R): Проверка существования и живого состояния цели под блокировкой.
            $drive = $conn->table('v_drives')
                ->where('id', $driveId)
                ->where('tenant_id', $tenantId)
                ->when($targetKind === 'drive', static fn (Builder $q): Builder => $q->lockForUpdate())
                ->first(['id', 'status']);

            if ($drive === null || $drive->status === 'deleting') {
                throw new RuntimeException('files.legal_hold.drive_unavailable');
            }

            if ($targetKind === 'subtree' || $targetKind === 'node') {
                $node = $conn->table('v_nodes')
                    ->where('id', $targetId)
                    ->where('drive_id', $driveId)
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first(['id', 'trashed_at']);

                if ($node === null || $node->trashed_at !== null) {
                    throw new RuntimeException('files.legal_hold.node_not_live');
                }
            } elseif ($targetKind === 'file') {
                $file = $conn->table('v_files')
                    ->where('id', $targetId)
                    ->where('tenant_id', $tenantId)
                    ->first(['id', 'node_id']);
                if ($file === null) {
                    throw new RuntimeException('files.legal_hold.file_not_found');
                }
                // Строгий порядок N -> F!
                $node = $conn->table('v_nodes')
                    ->where('id', $file->node_id)
                    ->where('drive_id', $driveId)
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->first(['id', 'trashed_at']);
                if ($node === null || $node->trashed_at !== null) {
                    throw new RuntimeException('files.legal_hold.node_not_live');
                }
                $lockedFile = $conn->table('v_files')
                    ->where('id', $targetId)
                    ->where('node_id', $node->id)
                    ->lockForUpdate()
                    ->first(['id']);
                if ($lockedFile === null) {
                    throw new RuntimeException('files.legal_hold.file_not_found');
                }
            } elseif ($targetKind === 'revision') {
                $rev = $conn->table('v_file_revisions')
                    ->where('id', $targetId)
                    ->where('tenant_id', $tenantId)
                    ->first(['id', 'file_id']);
                if ($rev === null) {
                    throw new RuntimeException('files.legal_hold.revision_not_found');
                }
                $file = $conn->table('v_files')
                    ->where('id', $rev->file_id)
                    ->where('tenant_id', $tenantId)
                    ->first(['id', 'node_id']);
                if ($file === null) {
                    throw new RuntimeException('files.legal_hold.file_not_found');
                }
                // Строгий порядок N -> F -> R (идентичен DeleteFileRevisionAction)!
                $node = $conn->table('v_nodes')
                    ->where('id', $file->node_id)
                    ->where('drive_id', $driveId)
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->first(['id', 'trashed_at']);
                if ($node === null || $node->trashed_at !== null) {
                    throw new RuntimeException('files.legal_hold.node_not_live');
                }
                $conn->table('v_files')->where('id', $file->id)->lockForUpdate()->first(['id']);
                $lockedRev = $conn->table('v_file_revisions')
                    ->where('id', $targetId)
                    ->where('file_id', $file->id)
                    ->lockForUpdate()
                    ->first(['id']);
                if ($lockedRev === null) {
                    throw new RuntimeException('files.legal_hold.revision_not_found');
                }
            }

            // ШАГ 3 (H): Блокировка существующих активных hold-записей цели (ORDER BY id ASC).
            $activeRows = $conn->table('att_legal_holds')
                ->where('tenant_id', $tenantId)
                ->where('drive_id', $driveId)
                ->where('target_kind', $targetKind)
                ->where('target_id', $targetId)
                ->where('status', 'active')
                ->whereNull('released_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'hold_until', 'statutory_floor_until']);

            $effectiveFloor = $floor;
            $existingEffectiveUntil = null;
            $existingWasIndefinite = false;

            foreach ($activeRows as $row) {
                $rowFloor = new DateTimeImmutable((string) $row->statutory_floor_until, new DateTimeZone('UTC'));
                if ($rowFloor > $effectiveFloor) {
                    $effectiveFloor = $rowFloor;
                }
                if ($row->hold_until === null) {
                    $existingWasIndefinite = true;
                } else {
                    $rowUntil = new DateTimeImmutable((string) $row->hold_until, new DateTimeZone('UTC'));
                    if ($existingEffectiveUntil === null || $rowUntil > $existingEffectiveUntil) {
                        $existingEffectiveUntil = $rowUntil;
                    }
                }
            }

            $effectiveUntil = $this->retention->resolveEffectiveUntil(
                requestedUntil: $requestedUntil,
                statutoryFloor: $effectiveFloor,
                now: $now,
                allowShortenAboveFloor: false,
                existingEffectiveUntil: $existingEffectiveUntil,
                existingWasIndefinite: $existingWasIndefinite,
            );

            $holdId = (string) $conn->selectOne('SELECT uuidv7() AS id')->id;
            $stamp = $now->format(DateTimeImmutable::ATOM);
            $conn->table('att_legal_holds')->insert([
                'id' => $holdId,
                'tenant_id' => $tenantId,
                'drive_id' => $driveId,
                'target_kind' => $targetKind,
                'target_id' => $targetId,
                'operation_id' => $operationId,
                'reason' => $reason,
                'status' => 'active',
                'document_category' => $documentCategory,
                'reporting_year' => $reportingYear,
                'statutory_floor_until' => $effectiveFloor->format(DateTimeImmutable::ATOM),
                'hold_until' => $effectiveUntil?->format(DateTimeImmutable::ATOM),
                'applied_by' => $appliedBy,
                'released_by' => null,
                'released_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);

            return [
                'legal_hold_id' => $holdId,
                'effective_hold_until' => $effectiveUntil?->format(DateTimeImmutable::ATOM),
                'statutory_floor_until' => $effectiveFloor->format(DateTimeImmutable::ATOM),
            ];
        });
    }
}

final readonly class EdufyLegalHoldDeletionGuard implements NodeDeletionGuard
{
    private const array SUPPORTED_OPERATIONS = [
        'trash_node',
        'purge_node',
        'delete_drive',
        'purge_drive_finish',
        'delete_file_revision',
    ];

    public function __construct(
        private VaulterDatabase $database,
    ) {}

    /**
     * Вызывается ВНУТРИ `VaulterDatabase::transaction()` ПОСЛЕ захвата штатных блокировок
     * (`T -> [D] -> N -> [F -> R]`) в `TrashNodeAction`, `PurgeNodeAction`, `DeleteDriveAction`,
     * `PurgeDriveStepAction::finish` и `DeleteFileRevisionAction`.
     *
     * Единый канонический DTO:
     *   `Vaulter\Drive\Data\Security\NodeDeletionCheck(
     *       string $operation,
     *       ?string $tenantId,
     *       string $driveId,
     *       ?string $nodeId,
     *       array $ancestorNodeIds,
     *       ?string $fileId,
     *       ?string $revisionId,
     *       string $actorRef,
     *   )`
     *
     * @throws NodeDeletionBlockedException
     */
    public function assertDeletable(NodeDeletionCheck $check): void
    {
        if (! in_array($check->operation, self::SUPPORTED_OPERATIONS, true)) {
            throw new NodeDeletionBlockedException('unknown_deletion_operation', null);
        }

        $conn = $this->database->connection();

        $baseQuery = $conn->table('att_legal_holds')
            ->where('drive_id', $check->driveId)
            ->when($check->tenantId !== null, static fn (Builder $q): Builder => $q->where('tenant_id', $check->tenantId))
            ->where('status', 'active')
            ->whereNull('released_at')
            ->where(static function (Builder $q): void {
                // Исключительная верхняя граница (402-ФЗ): активен строго пока `clock_timestamp() < hold_until`.
                $q->whereNull('hold_until')->orWhereRaw('clock_timestamp() < hold_until');
            });

        if ($check->operation === 'delete_drive' || $check->operation === 'purge_drive_finish') {
            $hold = $baseQuery
                ->where(static function (Builder $q) use ($check): void {
                    $q->where(static fn (Builder $d): Builder => $d->where('target_kind', 'drive')->where('target_id', $check->driveId))
                        ->orWhere(static fn (Builder $n): Builder => $n
                            ->whereIn('target_kind', ['node', 'subtree'])
                            ->whereIn('target_id', static function (Builder $sub) use ($check): void {
                                $sub->select('id')->from('v_nodes')->where('drive_id', $check->driveId);
                            }))
                        ->orWhere(static fn (Builder $f): Builder => $f
                            ->where('target_kind', 'file')
                            ->whereIn('target_id', static function (Builder $sub) use ($check): void {
                                $sub->select('v_files.id')
                                    ->from('v_files')
                                    ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                                    ->where('v_nodes.drive_id', $check->driveId);
                            }))
                        ->orWhere(static fn (Builder $r): Builder => $r
                            ->where('target_kind', 'revision')
                            ->whereIn('target_id', static function (Builder $sub) use ($check): void {
                                $sub->select('v_file_revisions.id')
                                    ->from('v_file_revisions')
                                    ->join('v_files', 'v_files.id', '=', 'v_file_revisions.file_id')
                                    ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                                    ->where('v_nodes.drive_id', $check->driveId);
                            }));
                })
                ->orderBy('id')
                ->sharedLock()
                ->first(['reason', 'hold_until']);

            $this->throwIfBlocked($hold);

            if ($check->operation === 'purge_drive_finish') {
                // Перед физическим удалением ревизий диска очищаем истёкшие/отозванные stream grants,
                // чтобы они не мешали законному purge после снятия hold (Audit A2 #29).
                $this->purgeStreamGrantsForDrive($check->driveId);
            }

            return;
        }

        if ($check->operation === 'delete_file_revision') {
            $subtreeAndAncestorIds = array_values(array_unique(array_filter([
                ...$check->ancestorNodeIds,
                $check->nodeId,
            ], static fn (?string $id): bool => $id !== null && $id !== '')));

            $hold = $baseQuery
                ->where(static function (Builder $q) use ($check, $subtreeAndAncestorIds): void {
                    $q->where(static fn (Builder $d): Builder => $d->where('target_kind', 'drive')->where('target_id', $check->driveId));

                    if ($subtreeAndAncestorIds !== []) {
                        $q->orWhere(static fn (Builder $s): Builder => $s->where('target_kind', 'subtree')->whereIn('target_id', $subtreeAndAncestorIds));
                    }
                    if ($check->nodeId !== null) {
                        $q->orWhere(static fn (Builder $n): Builder => $n->where('target_kind', 'node')->where('target_id', $check->nodeId));
                    }
                    if ($check->fileId !== null) {
                        $q->orWhere(static fn (Builder $f): Builder => $f->where('target_kind', 'file')->where('target_id', $check->fileId));
                    }
                    if ($check->revisionId !== null) {
                        $q->orWhere(static fn (Builder $r): Builder => $r->where('target_kind', 'revision')->where('target_id', $check->revisionId));
                    }
                })
                ->orderBy('id')
                ->sharedLock()
                ->first(['reason', 'hold_until']);

            $this->throwIfBlocked($hold);

            if ($check->revisionId !== null) {
                $this->purgeStreamGrantsForRevisions([$check->revisionId]);
            }

            return;
        }

        // Операции `trash_node` и `purge_node`: под уже взятой EXCLUSIVE блокировкой диска собираем
        // всё поддерево от `$check->nodeId`, а также его `v_files` и `v_file_revisions` в порядке ID ASC.
        $subtreeNodeIds = $this->collectLockedSubtreeNodeIds($check->driveId, $check->nodeId);
        $subtreeFileIds = $subtreeNodeIds === []
            ? []
            : array_map(
                static fn (mixed $v): string => (string) $v,
                $conn->table('v_files')->whereIn('node_id', $subtreeNodeIds)->orderBy('id')->lockForUpdate()->pluck('id')->all(),
            );
        $subtreeRevisionIds = $subtreeFileIds === []
            ? []
            : array_map(
                static fn (mixed $v): string => (string) $v,
                $conn->table('v_file_revisions')->whereIn('file_id', $subtreeFileIds)->orderBy('id')->lockForUpdate()->pluck('id')->all(),
            );

        $subtreeAndAncestorIds = array_values(array_unique(array_merge(
            $check->ancestorNodeIds,
            $subtreeNodeIds,
        )));

        $hold = $baseQuery
            ->where(static function (Builder $q) use ($check, $subtreeAndAncestorIds, $subtreeNodeIds, $subtreeFileIds, $subtreeRevisionIds): void {
                $q->where(static fn (Builder $d): Builder => $d->where('target_kind', 'drive')->where('target_id', $check->driveId));

                if ($subtreeAndAncestorIds !== []) {
                    $q->orWhere(static fn (Builder $s): Builder => $s->where('target_kind', 'subtree')->whereIn('target_id', $subtreeAndAncestorIds));
                }
                if ($subtreeNodeIds !== []) {
                    $q->orWhere(static fn (Builder $n): Builder => $n->where('target_kind', 'node')->whereIn('target_id', $subtreeNodeIds));
                }
                if ($subtreeFileIds !== []) {
                    $q->orWhere(static fn (Builder $f): Builder => $f->where('target_kind', 'file')->whereIn('target_id', $subtreeFileIds));
                }
                if ($subtreeRevisionIds !== []) {
                    $q->orWhere(static fn (Builder $r): Builder => $r->where('target_kind', 'revision')->whereIn('target_id', $subtreeRevisionIds));
                }
            })
            ->orderBy('id')
            ->sharedLock()
            ->first(['reason', 'hold_until']);

        $this->throwIfBlocked($hold);

        if ($check->operation === 'purge_node' && $subtreeRevisionIds !== []) {
            // Законный purge поддерева: удаляем просроченные/отозванные stream grants ДО удаления v_file_revisions.
            $this->purgeStreamGrantsForRevisions($subtreeRevisionIds);
        }
    }

    /** @return list<string> */
    private function collectLockedSubtreeNodeIds(string $driveId, ?string $rootNodeId): array
    {
        if ($rootNodeId === null || $rootNodeId === '') {
            return [];
        }

        $rows = $this->database->connection()->select(
            <<<'SQL'
            WITH RECURSIVE subtree(id) AS (
                SELECT id FROM v_nodes WHERE id = ? AND drive_id = ?
                UNION ALL
                SELECT n.id FROM v_nodes n INNER JOIN subtree s ON n.parent_id = s.id WHERE n.drive_id = ?
            )
            SELECT id FROM subtree ORDER BY id ASC
            SQL,
            [$rootNodeId, $driveId, $driveId],
        );

        return array_values(array_map(static fn (object $row): string => (string) $row->id, $rows));
    }

    /**
     * Удаляет просроченные и отозванные записи `att_document_stream_grants` (и отзывает оставшиеся
     * для законно удаляемой ревизии) строго ВНУТРИ транзакции purge ДО `DELETE FROM v_file_revisions`.
     *
     * @param  list<string>  $revisionIds
     */
    private function purgeStreamGrantsForRevisions(array $revisionIds): void
    {
        if ($revisionIds === []) {
            return;
        }

        $this->database->connection()
            ->table('att_document_stream_grants')
            ->whereIn('revision_id', $revisionIds)
            ->delete();
    }

    private function purgeStreamGrantsForDrive(string $driveId): void
    {
        $this->database->connection()
            ->table('att_document_stream_grants')
            ->where('drive_id', $driveId)
            ->delete();
    }

    private function throwIfBlocked(?object $hold): void
    {
        if ($hold === null) {
            return;
        }

        $holdUntil = $hold->hold_until !== null
            ? new DateTimeImmutable((string) $hold->hold_until, new DateTimeZone('UTC'))
            : null;

        throw new NodeDeletionBlockedException((string) $hold->reason, $holdUntil);
    }
}

/**
 * Порт pre-TX подготовки байтов (inline Base64 <= 15 MiB или Vaulter `v_upload_sessions`
 * из `files.documents.uploads.init` > 15 MiB) со сканированием ClamAV и коммитом в CAS.
 */
interface StagedDocumentPreparer
{
    /**
     * Выполняет проверку `v_upload_sessions` (вкл. `expires_at > now()`, `tenant_id`, `drive_id`,
     * `created_by`, `status = 'assembled'`, `received_bytes === total_size_bytes`) или декодирование
     * inline `content_base64`, серверный пересчёт SHA-256, `ContentStore::stage()`, `ClamAvContentScanner`,
     * `BlobStore::commitStaged()` и запись durable `att_document_staging`.
     */
    public function prepareAndCommitBlob(OperationRequest $request, string $hash, string $binding): void;
}

/**
 * Эталон pre-TX фазы `files.documents.store_immutable` в `WireKernel` (Audit A3 #17):
 * `WireKernel::handle()` (строка 84) вызывает `prepareCommand()` ДО входа в `dispatch()` (строка 112),
 * где происходит lookup сохранённого ответа в `IdempotencyRegistry`.
 *
 * Поэтому `prepareCommand()` ОБЯЗАН ПЕРВЫМ делом проверить `IdempotencyRegistry::find()`:
 * - если исход уже сохранён (`$stored !== null`), проверяются `authorizationBinding` и `inputHash`
 *   и метод НЕМЕДЛЕННО возвращается БЕЗ проверки `v_upload_sessions.expires_at` (`ErrorCode::Invalid`, HTTP 422, non-retryable, `files.staged_upload_expired`) и БЕЗ блобового I/O;
 * - затем `WireKernel::dispatch()` (строки 112–121) перепроверяет запись под блокировкой и возвращает
 *   сохранённый `200` с заголовком `Edufy-Idempotent-Replay: true` даже ПОСЛЕ истечения `expires_at` сессии!
 */
final readonly class StoreImmutableHandler
{
    public function __construct(
        private IdempotencyRegistry $idempotencyRegistry,
        private StagedDocumentPreparer $preparer,
    ) {}

    public function prepareCommand(OperationRequest $request, string $hash, string $binding): void
    {
        $stored = $this->idempotencyRegistry->find($request->caller->service, $request->operationId);
        if ($stored !== null) {
            if ($stored->authorizationBinding === null || ! hash_equals($stored->authorizationBinding, $binding)) {
                throw new WireException(ErrorCode::Forbidden);
            }
            if (! hash_equals($stored->inputHash, $hash)) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }

            // Немедленный возврат: НЕ проверяем `v_upload_sessions.expires_at` (`ErrorCode::Invalid`, HTTP 422, non-retryable, `files.staged_upload_expired`) и НЕ делаем blob I/O!
            // `WireKernel::dispatch()` вернёт сохранённый 200-ответ с `Edufy-Idempotent-Replay: true`.
            return;
        }

        // Только при первом выполнении (`$stored === null`): валидация `v_upload_sessions.expires_at`,
        // серверный SHA-256, ClamAV и `BlobStore::commitStaged()`.
        $this->preparer->prepareAndCommitBlob($request, $hash, $binding);
    }
}
