<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\Report;

final readonly class ReadPendingSnapshot
{
    public const string ACTION = 'moderation.pending_snapshot.read';

    public function __construct(private PrivacyReviewAuthority|false|null $authority = null, private TenantContext|false|null $tenant = null,
        private AuditPort|false|null $audit = null, private SettingsPort|false|null $settings = null) {}

    public function execute(string $snapshotId, string $caseId, string $actorId, ?string $schoolId): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.readpendingsnapshot.execute', 'moderation');
        $role = RuntimeOwnerAdmission::resolveCollaborator($this->authority, PrivacyReviewAuthority::class)->authorize(actorId: $actorId, platformOnly: true);
        $read = function () use ($snapshotId, $caseId, $actorId, $role, $schoolId): string {
            $readAt = CarbonImmutable::now();
            $case = $this->validate(snapshotId: $snapshotId, caseId: $caseId);
            $hours = $this->ttlHours();
            $record = new AuditRecord(action: self::ACTION, actorId: $actorId, actorRole: $role,
                panel: 'platform', schoolId: $schoolId, accessKind: 'read', objectType: 'mod_held_content',
                objectId: $snapshotId, scopeType: 'moderation_case', scopeId: $caseId,
                payload: ['case_id' => $caseId, 'snapshot_id' => $snapshotId, 'case_opened_at' => $case->created_at->toAtomString(),
                    'read_at' => $readAt->toISOString(), 'case_status' => $case->status->value,
                    'contour' => 'platform', 'ttl_hours' => $hours], createdAt: $readAt->toDateTimeImmutable());

            // AuditPort commits the event before the callback; a caller transaction is rejected.
            $result = RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->sensitiveRead(record: $record, read: function () use ($snapshotId, $caseId): string {
                return DB::transaction(function () use ($snapshotId, $caseId): string {
                    Report::query()->whereKey($caseId)->lockForUpdate()->firstOrFail();
                    $this->validate(snapshotId: $snapshotId, caseId: $caseId);

                    return HeldContent::query()->whereKey($snapshotId)->where('status', HeldContentStatus::Held)->lockForUpdate()->firstOrFail()->original_body;
                });
            });
            if (! is_string($result)) {
                throw new \LogicException('Snapshot reader returned an invalid body.');
            }

            return $result;
        };

        return $schoolId === null ? $read() : RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), $read);
    }

    private function validate(string $snapshotId, string $caseId): Report
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.readpendingsnapshot.validate', 'moderation');
        $case = Report::query()->whereKey($caseId)->firstOrFail();
        $snapshot = HeldContent::query()->whereKey($snapshotId)->firstOrFail(['id', 'case_id', 'content_ref', 'school_id', 'status']);
        if ($case->school_id !== RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() || $snapshot->case_id !== $case->id || $snapshot->school_id !== $case->school_id
            || $snapshot->content_ref !== ($case->reportable_ref ?? $case->reportable_id)
            || $snapshot->status !== HeldContentStatus::Held
            || ! in_array($case->status, [ReportStatus::Open, ReportStatus::InReview], true)
            || $case->created_at->isFuture()
            || CarbonImmutable::now()->greaterThan($case->created_at->addHours($this->ttlHours()))) {
            throw new AuthorizationException('Pending snapshot is unavailable for this case.');
        }

        return $case;
    }

    private function ttlHours(): int
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.readpendingsnapshot.ttlHours', 'moderation');
        $value = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'mod.pending_snapshot_ttl_hours');

        return is_numeric($value) ? (int) $value : 72;
    }
}
