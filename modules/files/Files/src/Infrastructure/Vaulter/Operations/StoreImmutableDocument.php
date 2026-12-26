<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Files\Infrastructure\Vaulter\LegalHoldLockService;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Actions\Content\ClaimScanWorkAction;
use Vaulter\Drive\Actions\Content\RequestScanWorkAction;
use Vaulter\Drive\Actions\Content\SettleScanWorkAction;
use Vaulter\Drive\Content\RevisionBlobLinks;
use Vaulter\Drive\Content\ScanAdmission;
use Vaulter\Drive\Content\ScanPolicyResolver;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Enums\ScanWorkState;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\DriveStoreRepository;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Repositories\FileStoreRepository;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Repositories\Uploads\UploadSessionStoreRepository;
use Vaulter\Drive\Support\NodeName;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\ValueObjects\Access\Actor;

final readonly class StoreImmutableDocument
{
    public function __construct(
        private VaulterDatabase $database,
        private EnsureCrmVaultFolder $vault,
        private OperationGuard $access,
        private InitDocumentUpload $uploads,
        private UploadSessionStoreRepository $sessions,
        private DriveStoreRepository $drives,
        private NodeStoreRepository $nodes,
        private FileStoreRepository $files,
        private FileRevisionStoreRepository $revisions,
        private RevisionBlobLinks $links,
        private ScanAdmission $admission,
        private ScanPolicyResolver $policies,
        private RequestScanWorkAction $requestScan,
        private ClaimScanWorkAction $claimScan,
        private SettleScanWorkAction $settleScan,
        private LegalHoldLockService $holds,
        private StatutoryRetentionCalculator $retention,
    ) {}

    public function execute(array $payload, array $prepared, string $owner, string $environment, Actor $actor,
        string $caller, string $operationId, string $correlation, string $fingerprint): array
    {
        $drive = $this->vault->drive($payload['drive_profile'], $owner, $environment, $actor);
        $this->database->lockAggregate('drives', $drive->id);
        $context = DriveContext::for($drive, $actor, $correlation);
        [$parent] = $this->vault->folder($context, $payload['folder_path']);
        $this->access->authorizeCreate($context, $parent);
        $parent = $parent->newQuery()->whereKey($parent->id)->lockForUpdate()->firstOrFail();
        $filename = $payload['filename'];
        if ($parent->children()->where('name_key', NodeName::key($filename))->whereNull('trashed_at')->exists()) {
            throw new WireException(ErrorCode::Conflict, [['reason' => 'files.document_exists']]);
        }
        $session = null;
        if (isset($payload['staged_upload_id'])) {
            $session = $this->uploads->session($payload['staged_upload_id'], (string) $actor->ref()->id, $caller, lock: true);
            if ((string) $session->drive_id !== (string) $drive->id || $session->id !== $prepared['session']->id) {
                throw new WireException(ErrorCode::Forbidden);
            }
            if ($session->result_node_id !== null || ! in_array($session->status, [UploadStatus::Assembled, UploadStatus::Committed], true)) {
                throw new WireException(ErrorCode::Conflict, [['reason' => 'files.staged_upload_consumed']]);
            }
        }

        $snapshot = $prepared['blob'];
        $blob = Blob::query()->whereKey($snapshot->id)->where('tenant_id', $drive->tenant_id)->first();
        if ($blob === null || ($drive->profile !== 'school-materials' && $blob->encryption_key_id === null)) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $this->drives->reserveBytes($drive, $snapshot->sizeBytes);
        $sequence = $this->admission->next($context);
        $mime = $payload['content_type'];
        $node = $this->nodes->create([
            'drive_id' => $drive->id, 'parent_id' => $parent->id, 'kind' => NodeKind::File, 'name' => $filename,
            'mime_type' => $mime, 'size_bytes' => $snapshot->sizeBytes,
            'extension' => mb_substr(mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION)), 0, 32) ?: null,
            'created_by' => $actor->ref()->id, 'content_modified_at' => now(), 'content_modified_by' => $actor->ref()->id,
            'properties' => ['files' => $payload['properties']],
        ]);
        $file = $this->files->create([
            'node_id' => $node->id, 'mime_type' => $mime, 'size_bytes' => $snapshot->sizeBytes,
            'created_by' => $actor->ref()->id,
        ]);
        $revision = $this->revisions->create([
            'file_id' => $file->id, 'number' => 1, 'blob_id' => $blob->id, 'status' => 'committed', 'keep_forever' => true,
            'sha256' => $snapshot->sha256, 'size_bytes' => $snapshot->sizeBytes, 'mime_type' => $mime,
            'declared_mime_type' => $mime, 'original_name' => $filename, 'scan_admission_sequence' => $sequence,
            'scan_status' => 'clean', 'created_by' => $actor->ref()->id, 'committed_at' => now(),
        ]);
        $this->links->attach($revision, $blob);
        $this->files->repointHead($file, $revision->id, $mime, $snapshot->sizeBytes, 1);
        $this->recordScan($context, $revision, $prepared, $operationId);

        $now = new DateTimeImmutable($this->database->connection()->scalar('SELECT clock_timestamp()'));
        $year = $payload['reporting_year'] ?? null;
        $category = $payload['document_category'];
        $floor = $this->retention->floor($category, $year, $now);
        $requested = $payload['legal_hold']['requested_until'] ?? null;
        if ($requested !== null && new DateTimeImmutable($requested) <= $now) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/legal_hold/requested_until', 'reason' => 'hold_until_in_past']]);
        }
        $until = $requested !== null ? max(new DateTimeImmutable($requested), $floor)
            : (! array_key_exists('requested_until', $payload['legal_hold']) && $floor > $now ? $floor : null);
        $hold = $this->holds->applyOrExtend($drive->tenant_id, $drive->id, 'revision', $revision->id,
            $payload['legal_hold']['reason'], $category, $year, $until, $actor->ref()->id, $operationId);

        if ($session?->status === UploadStatus::Assembled) {
            $this->sessions->markCommitted($session, $blob->id, $node->id, $revision->id, $fingerprint);
        } elseif ($session !== null) {
            $session->forceFill([
                'result_blob_id' => $blob->id, 'result_node_id' => $node->id, 'result_revision_id' => $revision->id,
                'input_fingerprint' => $fingerprint, 'cleanup_pending' => true, 'cleanup_available_at' => now(),
            ])->save();
        }

        return [
            'drive_id' => (string) $drive->id, 'node_id' => (string) $node->id, 'file_id' => (string) $file->id,
            'revision_id' => (string) $revision->id, 'blob_ref' => 'vaulter:'.$blob->id, 'sha256' => $snapshot->sha256,
            'size_bytes' => $snapshot->sizeBytes, 'encrypted' => $blob->encryption_key_id !== null, 'scan_status' => 'clean',
            'legal_hold_id' => $hold['legal_hold_id'],
            'statutory_floor_until' => StatutoryRetentionCalculator::timestamp(new DateTimeImmutable($hold['statutory_floor_until'])),
            'effective_hold_until' => $hold['effective_hold_until'] === null ? null
                : StatutoryRetentionCalculator::timestamp(new DateTimeImmutable($hold['effective_hold_until'])),
        ];
    }

    private function recordScan(DriveContext $context, FileRevision $revision, array $prepared, string $operationId): void
    {
        $this->database->connection()->table('v_file_revisions')->where('id', $revision->id)
            ->where('tenant_id', $context->drive->tenant_id)->lockForUpdate()->first(['id']);
        foreach ($this->policies->requiredSpecs($context->drive, $revision) as $spec) {
            if ($spec->scannerKey !== $prepared['scanner_key'] || $spec->scannerVersion !== $prepared['scanner_version']) {
                throw new WireException(ErrorCode::Unavailable, [['reason' => 'file_scanner_unavailable']]);
            }
            $work = $this->requestScan->ensure($revision, $spec, $operationId, $context);
            if ($work->state === ScanWorkState::Settled && $work->outcome === 'clean') {
                continue;
            }
            $now = new DateTimeImmutable($this->database->connection()->scalar('SELECT clock_timestamp()'));
            $attempt = $this->claimScan->execute($work->id, $work->generation, $now);
            if ($attempt === null || ! $this->settleScan->execute($attempt, $prepared['scan'])) {
                throw new WireException(ErrorCode::Unavailable, [['reason' => 'file_scan_evidence_unavailable']]);
            }
        }
        if ($revision->refresh()->scan_status !== 'clean') {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'virus_detected']]);
        }
    }
}
