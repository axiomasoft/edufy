<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Carbon\CarbonImmutable;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\Report;
use Edufy\Kernel\Audit\AuditKey;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Edufy\Kernel\Tenancy\TenantContext;
use Throwable;

final readonly class PendingSnapshotReadDetector
{
    public function __construct(private AuditReadFeed|false|null $feed = null, private PrivacyReviewAuthority|false|null $authority = null,
        private TenantContext|false|null $tenant = null) {}

    /** @return list<AuditKey> Actual read events with invalid historical authorization evidence. */
    public function violations(string $actorId, ?string $schoolId): array
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.queue.pendingsnapshotreaddetector.violations');
        \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \Moderation\Application\Ports\Identity\PrivacyReviewAuthority::class)->authorize(actorId: $actorId, platformOnly: true);
        $inspect = function (): array {
            $invalid = [];
            foreach (\Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->feed, \Moderation\Application\Ports\Platform\AuditReadFeed::class)->forAction(action: ReadPendingSnapshot::ACTION) as $entry) {
                $record = $entry['record'];
                $data = $record->payload ?? [];
                $case = Report::query()->find($record->scopeId);
                $snapshot = HeldContent::query()->find($record->objectId);
                $valid = false;
                try {
                    $opened = CarbonImmutable::parse(is_string($data['case_opened_at'] ?? null) ? $data['case_opened_at'] : 'invalid');
                    $read = CarbonImmutable::parse(is_string($data['read_at'] ?? null) ? $data['read_at'] : 'invalid');
                    $ttl = $data['ttl_hours'] ?? null;
                    $valid = $case !== null && $snapshot !== null
                        && $record->actorId !== null && $record->actorRole === 'platform_moderator'
                        && $record->panel === 'platform' && ($data['contour'] ?? null) === 'platform'
                        && $snapshot->case_id === $case->id && $snapshot->school_id === $case->school_id
                        && $record->schoolId === $case->school_id
                        && $record->scopeType === 'moderation_case' && $record->objectType === 'mod_held_content'
                        && $snapshot->content_ref === ($case->reportable_ref ?? $case->reportable_id)
                        && $record->createdAt !== null && $read->equalTo($record->createdAt)
                        && ($data['case_id'] ?? null) === $case->id && ($data['snapshot_id'] ?? null) === $snapshot->id
                        && $case->created_at->equalTo($opened)
                        && in_array($data['case_status'] ?? null, ['open', 'in_review'], true)
                        && is_int($ttl) && $ttl >= 1 && $ttl <= 720
                        && $read->greaterThanOrEqualTo($opened) && $read->lessThanOrEqualTo($opened->addHours($ttl))
                        && ($case->resolved_at === null || $read->lessThanOrEqualTo($case->resolved_at));
                } catch (Throwable) {
                    $valid = false;
                }
                if (! $valid) {
                    $invalid[] = $entry['key'];
                }
            }

            return $invalid;
        };

        return $schoolId === null ? $inspect() : \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $inspect);
    }
}
