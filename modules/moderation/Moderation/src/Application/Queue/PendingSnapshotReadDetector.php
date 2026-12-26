<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\Eloquent\Model;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\Report;
use Throwable;

final readonly class PendingSnapshotReadDetector
{
    public function __construct(private AuditReadFeed|false|null $feed = null, private PrivacyReviewAuthority|false|null $authority = null,
        private TenantContext|false|null $tenant = null) {}

    /** @return list<AuditKey> Actual read events with invalid historical authorization evidence. */
    public function violations(string $actorId, ?string $schoolId): array
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.pendingsnapshotreaddetector.violations', 'moderation');
        RuntimeOwnerAdmission::resolveCollaborator($this->authority, PrivacyReviewAuthority::class)->authorize(actorId: $actorId, platformOnly: true);
        $inspect = function (): array {
            $entries = RuntimeOwnerAdmission::resolveCollaborator($this->feed, AuditReadFeed::class)->forAction(action: ReadPendingSnapshot::ACTION);
            // Same tenant scope and invalid-uuid failure as per-event find().
            $cases = $this->modelsByKey(Report::class, array_map(static fn (array $entry): ?string => $entry['record']->scopeId, $entries));
            $snapshots = $this->modelsByKey(HeldContent::class, array_map(static fn (array $entry): ?string => $entry['record']->objectId, $entries));
            $invalid = [];
            foreach ($entries as $entry) {
                $record = $entry['record'];
                $data = $record->payload ?? [];
                $case = $this->modelFor($cases, $record->scopeId);
                $snapshot = $this->modelFor($snapshots, $record->objectId);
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

        return $schoolId === null ? $inspect() : RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), $inspect);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  list<string|null>  $ids
     * @return array<string, TModel>
     */
    private function modelsByKey(string $model, array $ids): array
    {
        $keys = [];
        foreach ($ids as $id) {
            if (is_string($id)) {
                $keys[$id] = $id;
            }
        }
        if ($keys === []) {
            return [];
        }

        $found = [];
        foreach (array_chunk(array_values($keys), 500) as $chunk) {
            foreach ($model::query()->whereKey($chunk)->get() as $row) {
                $key = (string) $row->getKey();
                $found[$this->uuidLookupKey($key)] = $row;
            }
        }

        return $found;
    }

    /**
     * @template TModel of Model
     *
     * @param  array<string, TModel>  $models
     * @return TModel|null
     */
    private function modelFor(array $models, ?string $id): ?Model
    {
        if ($id === null) {
            return null;
        }

        return $models[$this->uuidLookupKey($id)] ?? null;
    }

    /** PostgreSQL accepts uppercase, compact and braced UUID input; whereKey still validates it in SQL. */
    private function uuidLookupKey(string $id): string
    {
        return str_replace(['-', '{', '}'], '', strtolower($id));
    }
}
