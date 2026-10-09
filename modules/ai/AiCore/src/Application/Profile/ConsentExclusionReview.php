<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Models\PrivacyReviewResolution;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use AiCore\Application\Ports\Identity\ConsentHistory;
use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class ConsentExclusionReview
{
    /** @var array<string, class-string<Model>> */
    private const array TARGETS = ['knowledge' => KnowledgeMapEntry::class, 'recommendation' => AiRecommendation::class, 'summary' => AiLessonSummary::class];

    public function __construct(private ConsentHistory|false|null $history = null, private PrivacyReviewAuthority|false|null $authority = null,
        private TenantContext|false|null $tenant = null, private ErasureReviewSource|false|null $erasure = null, private DataLifecycleRegistry|false|null $lifecycle = null,
        private AuditPort|false|null $audit = null, private SettingsPort|false|null $settings = null, private RetentionHoldFacts|false|null $holds = null) {}

    /** @return list<array{student_id: string, episode_id: string, episode_kind: string, target_type: string, target_id: string, school_id: ?string, requested_at: string}> */
    public function queue(string $actorId, bool $overdueOnly = false): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.profile.consentexclusionreview.queue');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \AiCore\Application\Ports\Identity\PrivacyReviewAuthority::class)->authorize(actorId: $actorId);
        $students = [];
        $collect = function () use (&$students): void {
            foreach (self::TARGETS as $type => $model) {
                array_push($students, ...ModelSnapshot::stringList($model::query()
                    ->where($type === 'knowledge' ? 'source_school_id' : 'school_id', \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId())
                    ->pluck('student_id')->all()));
            }
        };
        if (\AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->isPlatform()) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->lifecycle, \AiCore\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext($collect);
        } else {
            $collect();
        }
        $rows = [];
        foreach (array_unique($students) as $student) {
            $targets = $overdueOnly ? $this->overdue($student, $actorId) : $this->pending($student, $actorId);
            foreach ($targets as $target) {
                $rows[] = ['student_id' => $student, ...$target];
            }
        }

        return $rows;
    }

    /** @return list<array{episode_id: string, episode_kind: string, target_type: string, target_id: string, school_id: ?string, requested_at: string}> */
    public function pending(string $studentId, string $actorId): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.profile.consentexclusionreview.pending');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \AiCore\Application\Ports\Identity\PrivacyReviewAuthority::class)->authorize(actorId: $actorId);
        if (! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->isPlatform()) {
            return $this->targets(studentId: $studentId);
        }
        $rows = [];
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->lifecycle, \AiCore\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext(function () use ($studentId, &$rows): void {
            array_push($rows, ...$this->targets(studentId: $studentId));
        });

        return $rows;
    }

    public function resolve(string $studentId, string $episodeId, string $targetType, string $targetId,
        string $actorId, string $decision, string $reason, ?string $schoolId): PrivacyReviewResolution
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.profile.consentexclusionreview.resolve');
        $role = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \AiCore\Application\Ports\Identity\PrivacyReviewAuthority::class)->authorize(actorId: $actorId);
        if (! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->isPlatform()) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);
        }
        if (! in_array($decision, ['exclude', 'tombstone'], true) || trim($reason) === '' || ! isset(self::TARGETS[$targetType])) {
            throw ValidationException::withMessages(['decision' => 'Explicit privacy resolution and reason required.']);
        }
        $resolve = function () use ($studentId, $episodeId, $targetType, $targetId, $actorId, $decision, $reason, $schoolId, $role): PrivacyReviewResolution {
            return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \AiCore\Application\Ports\Identity\ConsentHistory::class)->synchronized(studentId: $studentId, operation: function () use ($studentId, $episodeId, $targetType, $targetId, $actorId, $decision, $reason, $schoolId, $role): PrivacyReviewResolution {
                $existing = PrivacyReviewResolution::query()->where('student_id', $studentId)->where('episode_id', $episodeId)
                    ->where('target_type', $targetType)->where('target_id', $targetId)->first();
                if ($existing !== null) {
                    if ($existing->decision !== $decision || $existing->reason !== $reason) {
                        throw ValidationException::withMessages(['decision' => 'Conflicting immutable resolution.']);
                    }

                    return $existing;
                }
                $target = collect($this->targets(studentId: $studentId))->first(fn (array $row): bool => $row['episode_id'] === $episodeId && $row['target_type'] === $targetType && $row['target_id'] === $targetId);
                if ($target === null || ($target['episode_kind'] === 'erasure') !== ($decision === 'tombstone')) {
                    throw ValidationException::withMessages(['target' => 'No matching pending privacy task.']);
                }
                $model = self::TARGETS[$targetType];
                $query = $model::query()->where($targetType === 'knowledge' ? 'source_school_id' : 'school_id', $schoolId)->whereKey($targetId);
                $query->lockForUpdate()->firstOrFail();
                $updates = ['excluded_from_aggregate' => true];
                $hold = null;
                if ($decision === 'tombstone') {
                    $hold = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->holds, \AiCore\Application\Ports\Platform\RetentionHoldFacts::class)->skipReason(modelClass: $model, rowId: $targetId);
                    if ($hold === null) {
                        $updates += ['tombstoned_at' => now()];
                        $updates += match ($targetType) {
                            'knowledge' => ['mastery' => 0, 'sessions_count' => 0, 'error_count' => 0, 'error_patterns' => null, 'topic' => 'erased:'.$targetId, 'subtopic' => null],
                            'recommendation' => ['title' => '', 'body' => '', 'evidence' => '{}'],
                            'summary' => ['summary' => '', 'highlights' => null, 'concerns' => null],
                        };
                    }
                }
                match ($targetType) {
                    'knowledge' => KnowledgeMapEntry::query()->whereKey($targetId)->where('source_school_id', $schoolId)->update($updates),
                    'recommendation' => AiRecommendation::query()->whereKey($targetId)->update($updates),
                    'summary' => AiLessonSummary::query()->whereKey($targetId)->update($updates),
                };
                $resolution = PrivacyReviewResolution::query()->create([
                    'student_id' => $studentId, 'school_id' => $schoolId, 'episode_id' => $episodeId,
                    'episode_kind' => $target['episode_kind'], 'target_type' => $targetType, 'target_id' => $targetId,
                    'actor_id' => $actorId, 'actor_role' => $role, 'decision' => $decision, 'reason' => $reason, 'resolved_at' => now(),
                ]);
                \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(action: 'ai.privacy_review.resolved', actorId: $actorId,
                    actorRole: $role, schoolId: $schoolId, objectType: 'ai_privacy_review_resolution', objectId: $resolution->id,
                    payload: ['episode_id' => $episodeId, 'target_id' => $targetId, 'decision' => $decision, 'retention_basis' => $hold]));

                return $resolution;
            });
        };

        return $schoolId === null ? \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: $resolve)
            : \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $resolve);
    }

    /** @return list<array{episode_id: string, episode_kind: string, target_type: string, target_id: string, school_id: ?string, requested_at: string}> */
    public function overdue(string $studentId, string $actorId): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.profile.consentexclusionreview.overdue');
        $rows = $this->pending(studentId: $studentId, actorId: $actorId);

        return array_values(array_filter($rows, function (array $row): bool {
            $read = fn (): mixed => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'privacy.ai_profile_revocation_review_sla_hours',
                scopeIds: $row['school_id'] === null ? [] : ['school' => $row['school_id']]);
            $hours = $row['school_id'] === null ? \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: $read)
                : \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $row['school_id'], operation: $read);

            return CarbonImmutable::parse($row['requested_at'])->lessThan(CarbonImmutable::now()->subHours(is_numeric($hours) ? (int) $hours : 72));
        }));
    }

    /** @return list<array{episode_id: string, episode_kind: string, target_type: string, target_id: string, school_id: ?string, requested_at: string}> */
    private function targets(string $studentId): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.profile.consentexclusionreview.targets');
        $school = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId();
        $episodes = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \AiCore\Application\Ports\Identity\ConsentHistory::class)->revocations(studentId: $studentId, type: 'ai_behavior_analysis', schoolId: $school);
        $requests = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->erasure, \AiCore\Application\Ports\Platform\ErasureReviewSource::class)->requests(studentId: $studentId);
        if ($school !== null) {
            array_push($episodes, ...\AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: fn (): array => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \AiCore\Application\Ports\Identity\ConsentHistory::class)->revocations(studentId: $studentId, type: 'ai_behavior_analysis', schoolId: null)));
            array_push($requests, ...\AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: fn (): array => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->erasure, \AiCore\Application\Ports\Platform\ErasureReviewSource::class)->requests(studentId: $studentId)));
        }
        $sources = [];
        foreach ($episodes as $episode) {
            $sources[] = ['id' => $episode->id, 'kind' => 'consent', 'at' => $episode->grantedAt];
        }
        foreach ($requests as $request) {
            $sources[] = ['id' => $request['id'], 'kind' => 'erasure', 'at' => $request['requested_at']];
        }
        $rows = [];
        foreach (self::TARGETS as $type => $model) {
            foreach ($model::query()->where('student_id', $studentId)->where($type === 'knowledge' ? 'source_school_id' : 'school_id', $school)->get() as $target) {
                foreach ($sources as $source) {
                    $createdAt = $target->getAttribute('created_at');
                    if (! $createdAt instanceof CarbonInterface || $createdAt->greaterThan(CarbonImmutable::parse($source['at']))
                        || PrivacyReviewResolution::query()->where('episode_id', $source['id'])->where('target_type', $type)->where('target_id', $target->getKey())->exists()) {
                        continue;
                    }
                    $rows[] = ['episode_id' => $source['id'], 'episode_kind' => $source['kind'], 'target_type' => $type,
                        'target_id' => ModelSnapshot::scalarKeyString(model: $target), 'school_id' => $school, 'requested_at' => $source['at']];
                }
            }
        }

        return $rows;
    }
}
