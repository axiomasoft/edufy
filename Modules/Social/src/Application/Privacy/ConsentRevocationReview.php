<?php

declare(strict_types=1);

namespace Social\Application\Privacy;

use Carbon\CarbonImmutable;
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\PrivacyReviewAuthority;
use Illuminate\Validation\ValidationException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialPostRef;
use Social\Domain\Models\ConsentReviewResolution;
use Social\Domain\Models\PostMeta;

final readonly class ConsentRevocationReview
{
    public function __construct(private ConsentHistory|false|null $history = null, private PrivacyReviewAuthority|false|null $authority = null,
        private SocialPort|false|null $social = null, private TenantContext|false|null $tenant = null, private AuditPort|false|null $audit = null,
        private SettingsPort|false|null $settings = null) {}

    /** @return list<array{student_id: string, episode_id: string, target_id: string, post_ref: string, revoked_at: string}> */
    public function queue(string $actorId, bool $overdueOnly = false): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.privacy.consentrevocationreview.queue');
        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \Identity\Contracts\PrivacyReviewAuthority::class)->authorize(actorId: $actorId);
        $students = [];
        foreach (PostMeta::query()->where('school_id', \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId())->get() as $post) {
            array_push($students, ...($post->depicted_student_ids ?? []));
            if ($post->about_student_id !== null) {
                $students[] = $post->about_student_id;
            }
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

    /** @return list<array{episode_id: string, target_id: string, post_ref: string, revoked_at: string}> */
    public function pending(string $studentId, string $actorId): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.privacy.consentrevocationreview.pending');
        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \Identity\Contracts\PrivacyReviewAuthority::class)->authorize(actorId: $actorId);
        $school = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId();
        $episodes = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \Identity\Contracts\ConsentHistory::class)->revocations(studentId: $studentId, type: 'media_publication', schoolId: $school);
        if ($school !== null) {
            array_push($episodes, ...\Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: fn (): array => \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \Identity\Contracts\ConsentHistory::class)->revocations(studentId: $studentId, type: 'media_publication', schoolId: null)));
        }
        $targets = PostMeta::query()->where('school_id', $school)
            ->where(fn ($query) => $query->where('about_student_id', $studentId)->orWhereJsonContains('depicted_student_ids', $studentId))->get();
        $public = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->social, \Social\Contracts\SocialPort::class)->publicPostRefs(postRefs: ModelSnapshot::stringList($targets->pluck('sockit_post_ref')->all()));
        $pending = [];
        foreach ($episodes as $episode) {
            foreach ($targets as $target) {
                if (! in_array($target->sockit_post_ref, $public, true)
                    || $target->created_at->greaterThan(CarbonImmutable::parse($episode->grantedAt))
                    || ConsentReviewResolution::query()->where('episode_id', $episode->id)->where('target_id', $target->id)->exists()) {
                    continue;
                }
                $pending[] = ['episode_id' => $episode->id, 'target_id' => $target->id,
                    'post_ref' => $target->sockit_post_ref, 'revoked_at' => $episode->grantedAt];
            }
        }

        return $pending;
    }

    public function resolve(string $studentId, string $episodeId, string $targetId, string $actorId,
        string $decision, string $reason): ConsentReviewResolution
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.privacy.consentrevocationreview.resolve');
        $role = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->authority, \Identity\Contracts\PrivacyReviewAuthority::class)->authorize(actorId: $actorId);
        if (! in_array($decision, ['hide', 'retain'], true) || trim($reason) === '') {
            throw ValidationException::withMessages(['decision' => 'A human decision and reason are required.']);
        }

        return \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \Identity\Contracts\ConsentHistory::class)->synchronized(studentId: $studentId, operation: function () use ($studentId, $episodeId, $targetId, $actorId, $decision, $reason, $role): ConsentReviewResolution {
            $existing = ConsentReviewResolution::query()->where('student_id', $studentId)->where('episode_id', $episodeId)->where('target_id', $targetId)->first();
            if ($existing !== null) {
                if ($existing->decision !== $decision || $existing->reason !== $reason) {
                    throw ValidationException::withMessages(['decision' => 'The episode already has a different immutable decision.']);
                }

                return $existing;
            }
            $target = collect($this->pending(studentId: $studentId, actorId: $actorId))
                ->first(fn (array $row): bool => $row['episode_id'] === $episodeId && $row['target_id'] === $targetId);
            if ($target === null) {
                throw ValidationException::withMessages(['target' => 'No pending review in this contour.']);
            }
            $resolution = ConsentReviewResolution::query()->create([
                'student_id' => $studentId, 'school_id' => \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId(), 'episode_id' => $episodeId,
                'episode_kind' => 'consent', 'target_type' => 'post', 'target_id' => $targetId,
                'actor_id' => $actorId, 'actor_role' => $role, 'decision' => $decision, 'reason' => $reason, 'resolved_at' => now(),
            ]);
            \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(action: 'social.consent_review.resolved', actorId: $actorId,
                actorRole: $role, schoolId: \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId(), objectType: 'soc_consent_review_resolution',
                objectId: $resolution->id, payload: ['episode_id' => $episodeId, 'target_id' => $targetId, 'decision' => $decision]));
            if ($decision === 'hide') {
                \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->social, \Social\Contracts\SocialPort::class)->hide(postRef: new SocialPostRef(ref: $target['post_ref']));
            }

            return $resolution;
        });
    }

    /** @return list<array{episode_id: string, target_id: string, post_ref: string, revoked_at: string}> */
    public function overdue(string $studentId, string $actorId): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.privacy.consentrevocationreview.overdue');
        $school = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId();
        $hours = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Platform\Contracts\SettingsPort::class)->resolve(key: 'soc.consent_revocation_review_sla_hours', scopeIds: $school === null ? [] : ['school' => $school]);
        $threshold = CarbonImmutable::now()->subHours(is_numeric($hours) ? (int) $hours : 72);

        return array_values(array_filter($this->pending(studentId: $studentId, actorId: $actorId),
            fn (array $target): bool => CarbonImmutable::parse($target['revoked_at'])->lessThan($threshold)));
    }
}
