<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Files\Infrastructure\Vaulter\LegalHoldLockService;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class ApplyDocumentLegalHold
{
    public function __construct(
        private VaulterDatabase $database,
        private EnsureCrmVaultFolder $vault,
        private OperationGuard $access,
        private LegalHoldLockService $holds,
        private StatutoryRetentionCalculator $retention,
    ) {}

    public function execute(array $payload, string $environment, Actor $actor, string $operationId, string $correlation, bool $platformAdmin): array
    {
        $drive = $this->vault->find($payload['drive_id'], $environment);
        $kind = $payload['target_kind'];
        $target = $payload['target_id'];
        if ($kind === 'drive' && $target !== $payload['drive_id']) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/target_id', 'reason' => 'invalid_drive_hold_target']]);
        }
        $this->database->lockAggregate('drives', $drive->id);
        $nodeId = match ($kind) {
            'drive' => $drive->root_node_id,
            'file' => File::query()->whereKey($target)->value('node_id'),
            'revision' => FileRevision::query()->whereKey($target)->first()?->file()->value('node_id'),
            default => $target,
        };
        $node = Node::query()->whereKey($nodeId)->where('drive_id', $drive->id)->whereNull('trashed_at')->first()
            ?? throw new WireException(ErrorCode::NotFound);
        $this->access->authorize(DriveContext::for($drive, $actor, $correlation), Ability::Manage, $node);

        $db = $this->database->connection();
        $now = new DateTimeImmutable($db->scalar('SELECT clock_timestamp()'));
        $year = $payload['reporting_year'] ?? null;
        $until = isset($payload['requested_until']) ? new DateTimeImmutable($payload['requested_until']) : null;
        if ($until !== null && $until <= $now) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/requested_until', 'reason' => 'hold_until_in_past']]);
        }
        if ($until !== null && $until < $this->retention->floor($payload['document_category'], $year, $now)) {
            throw self::belowFloor();
        }

        $scope = ['tenant_id' => $drive->tenant_id, 'drive_id' => $drive->id, 'target_kind' => $kind, 'target_id' => $target];
        $active = $db->table('att_legal_holds')->where($scope)->where('status', 'active');
        $admittedUntil = $until;
        $shortened = [];
        if ($platformAdmin && $until !== null) {
            foreach ((clone $active)->orderBy('id')->get(['id', 'hold_until', 'statutory_floor_until']) as $row) {
                if ($until < new DateTimeImmutable($row->statutory_floor_until)) {
                    throw self::belowFloor();
                }
                if ($row->hold_until !== null && new DateTimeImmutable($row->hold_until) > $until) {
                    $shortened[$row->id] = $row->hold_until;
                    $admittedUntil = max($admittedUntil, new DateTimeImmutable($row->hold_until));
                }
            }
        }
        try {
            $hold = $this->holds->applyOrExtend($drive->tenant_id, $drive->id, $kind, $target, $payload['reason'],
                $payload['document_category'], $year, $admittedUntil, $actor->ref()->id, $operationId);
        } catch (ConflictHttpException $error) {
            if ($error->getMessage() === 'files.legal_hold.below_statutory_floor') {
                throw self::belowFloor();
            }
            throw $error;
        }
        if ($shortened !== []) {
            $effective = StatutoryRetentionCalculator::timestamp($until);
            (clone $active)->whereIn('id', array_keys($shortened))->update(['hold_until' => $effective, 'updated_at' => $now]);
            $db->table('att_legal_holds')->where($scope)->where('id', $hold['legal_hold_id'])->update([
                'requested_until' => $effective, 'hold_until' => $hold['effective_hold_until'] === null ? null : $effective,
            ]);
            $db->table('v_activity')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $drive->tenant_id, 'drive_id' => $drive->id,
                'actor_id' => $actor->ref()->id, 'actor_type' => 'user', 'verb' => 'files.document.hold_shortened',
                'target_type' => $kind, 'target_id' => $target, 'created_at' => $now,
                'context' => json_encode(['operation_id' => $operationId, 'prior_hold_until' => $shortened,
                    'new_hold_until' => $effective], JSON_THROW_ON_ERROR),
            ]);
            if ($hold['effective_hold_until'] !== null) {
                $hold['effective_hold_until'] = $effective;
            }
        }
        $created = $db->table('att_legal_holds')->where('tenant_id', $drive->tenant_id)
            ->where('id', $hold['legal_hold_id'])->value('created_at');

        return [
            'legal_hold_id' => $hold['legal_hold_id'], 'drive_id' => (string) $drive->id, 'target_kind' => $kind,
            'target_id' => $target, 'reason' => $payload['reason'],
            'effective_hold_until' => $hold['effective_hold_until'] === null ? null : StatutoryRetentionCalculator::timestamp(new DateTimeImmutable($hold['effective_hold_until'])),
            'statutory_floor_until' => StatutoryRetentionCalculator::timestamp(new DateTimeImmutable($hold['statutory_floor_until'])),
            'created_at' => StatutoryRetentionCalculator::timestamp(new DateTimeImmutable($created)),
        ];
    }

    private static function belowFloor(): WireException
    {
        return new WireException(ErrorCode::Invalid, [['pointer' => '/payload/requested_until', 'reason' => 'statutory_minimum_cannot_be_reduced']]);
    }
}
