<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

use Carbon\CarbonImmutable;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Scans\ScanRecords;
use Files\Domain\Models\Binding;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;
use Illuminate\Support\Str;

/**
 * Download allows only a current clean verdict. Public visibility does not skip owner permission, expiry, or revision.
 */
final readonly class DownloadAuthorization
{
    public function __construct(
        private ObjectPermission $permission,
        private ScanRecords $scans,
    ) {}

    public function authorize(File $file, string $callerService, string $actorAccountId, ?string $principal, string $purpose, ?int $expectedRevision, string $scopeType, ?string $scopeId): DownloadReceipt
    {
        $owner = $this->assertAllowed($file, $callerService, $actorAccountId, $purpose, $expectedRevision, $scopeId);
        $receipt = new DownloadReceipt;
        $receipt->forceFill([
            'id' => (string) Str::uuid7(),
            'file_version_id' => $file->id,
            'caller_service' => $callerService,
            'owner_service' => $owner['service'],
            'actor_account_id' => $actorAccountId,
            'scan_revision' => (int) $file->scan_revision,
            'sha256' => (string) $file->sha256,
            'object_type' => $owner['type'],
            'object_id' => $owner['id'],
            'expected_object_revision' => $owner['expected_object_revision'],
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'purpose' => $purpose,
            'expires_at' => CarbonImmutable::now('UTC')->addMinutes(15),
        ])->save();

        return $receipt;
    }

    /**
     * @return array{service: string, type: string, id: string, expected_object_revision: int|null, expected_scan_revision: int|null}
     */
    public function assertAllowed(File $file, string $callerService, ?string $accountId, string $purpose, ?int $expectedRevision, ?string $scopeId = null): array
    {
        $owner = $this->owner($file, $callerService);
        if ($owner['service'] === 'government' && $owner['type'] === 'contingent_export' && $callerService !== 'government') {
            throw new DownloadDenied('denied');
        }
        if ($expectedRevision !== null && $expectedRevision !== (int) $file->scan_revision) {
            throw new DownloadDenied('stale');
        }
        if ($file->expires_at !== null && $file->expires_at->isPast()) {
            throw new DownloadDenied('expired');
        }
        if (! $this->scans->isCurrentClean($file->id)) {
            throw new DownloadDenied('unclean');
        }
        $this->assertBindingCurrent($file->id);
        if ($owner['expected_scan_revision'] !== null && $owner['expected_scan_revision'] !== (int) $file->scan_revision) {
            throw new DownloadDenied('stale');
        }
        if (! $this->permission->allows(
            ownerService: $owner['service'],
            objectType: $owner['type'],
            objectId: $owner['id'],
            accountId: $accountId,
            scopeId: $scopeId ?? $file->school_id,
            purpose: $this->permissionPurpose($file, $owner['service'], $owner['type'], $purpose),
            expectedRevision: $owner['expected_object_revision'],
        )) {
            throw new DownloadDenied('denied');
        }

        return $owner;
    }

    public function receiptStillValid(DownloadReceipt $receipt, File $file, ?string $principal): void
    {
        if ($receipt->revoked_at !== null || $receipt->expires_at->isPast()) {
            throw new DownloadDenied('revoked');
        }
        if ($receipt->sha256 !== (string) $file->sha256 || (int) $receipt->scan_revision !== (int) $file->scan_revision) {
            throw new DownloadDenied('stale');
        }
        if ($file->expires_at !== null && $file->expires_at->isPast()) {
            throw new DownloadDenied('expired');
        }
        if (! $this->scans->isCurrentClean($file->id)) {
            throw new DownloadDenied('unclean');
        }
        $this->assertBindingCurrent($file->id);
        if (! $this->permission->allows(
            ownerService: $receipt->owner_service,
            objectType: $receipt->object_type,
            objectId: $receipt->object_id,
            accountId: $receipt->actor_account_id,
            scopeId: $receipt->scope_id ?? $file->school_id,
            purpose: $this->permissionPurpose($file, $receipt->owner_service, $receipt->object_type, $receipt->purpose),
            expectedRevision: $receipt->expected_object_revision,
        )) {
            throw new DownloadDenied('denied');
        }
    }

    /**
     * @return array{service: string, type: string, id: string, expected_object_revision: int|null, expected_scan_revision: int|null}
     */
    private function owner(File $file, string $callerService): array
    {
        if (is_string($file->owner_service) && $file->owner_service !== '' && is_string($file->attachable_type) && is_string($file->attachable_id)) {
            return [
                'service' => $file->owner_service,
                'type' => $file->attachable_type,
                'id' => $file->attachable_id,
                'expected_object_revision' => $file->expected_object_revision,
                'expected_scan_revision' => null,
            ];
        }
        $line = PreparedAttachmentFile::query()->where('file_version_id', $file->id)->orderByDesc('id')->first();
        if (! $line instanceof PreparedAttachmentFile) {
            throw new DownloadDenied('unbound');
        }
        $prepared = PreparedAttachment::query()->find($line->prepared_id);
        if (! $prepared instanceof PreparedAttachment || $prepared->caller_service !== $callerService || $prepared->expires_at->isPast()) {
            throw new DownloadDenied('expired');
        }

        return [
            'service' => $prepared->caller_service,
            'type' => $prepared->object_type,
            'id' => $prepared->object_id,
            'expected_object_revision' => $prepared->expected_object_revision,
            'expected_scan_revision' => (int) $line->expected_scan_revision,
        ];
    }

    private function assertBindingCurrent(string $fileVersionId): void
    {
        $any = Binding::query()->where('file_version_id', $fileVersionId)->exists();
        $active = Binding::query()->where('file_version_id', $fileVersionId)->whereNull('revoked_at')->exists();
        if ($any && ! $active) {
            throw new DownloadDenied('revoked');
        }
    }

    private function permissionPurpose(File $file, string $owner, string $type, string $purpose): string
    {
        if ($owner !== 'government' || $type !== 'contingent_export') {
            return $purpose;
        }
        if ($purpose !== 'downloads.authorize') {
            throw new DownloadDenied('denied');
        }

        return $purpose.'.file_'.str_replace('-', '', $file->id).'.sha256_'.$file->sha256;
    }
}
