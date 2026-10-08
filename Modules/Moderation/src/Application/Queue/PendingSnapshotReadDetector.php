<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Carbon\CarbonImmutable;
use Identity\Contracts\PrivacyReviewAuthority;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\Report;
use Platform\Contracts\AuditKey;
use Platform\Contracts\AuditReadFeed;
use Platform\Contracts\TenantContext;
use Throwable;

final readonly class PendingSnapshotReadDetector
{
    public function __construct(private AuditReadFeed $feed, private PrivacyReviewAuthority $authority,
        private TenantContext $tenant) {}

    /** @return list<AuditKey> Actual read events with invalid historical authorization evidence. */
    public function violations(string $actorId, ?string $schoolId): array
    {
        $this->authority->authorize(actorId: $actorId, platformOnly: true);
        $inspect = function (): array {
            $invalid = [];
            foreach ($this->feed->forAction(action: ReadPendingSnapshot::ACTION) as $entry) {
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

        return $schoolId === null ? $inspect() : $this->tenant->runForSchool(schoolId: $schoolId, operation: $inspect);
    }
}
