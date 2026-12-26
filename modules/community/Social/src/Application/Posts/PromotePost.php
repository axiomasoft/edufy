<?php

declare(strict_types=1);

namespace Social\Application\Posts;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Social\Application\Privacy\ScopeProjector;
use Social\Application\Resolvers\ActorResolver;
use Social\Application\SocialEvents;
use Social\Application\SocialGateException;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Events\PostPromoted;
use Social\Domain\Models\PostMeta;
use Social\Domain\Models\PostPromotion;

final readonly class PromotePost
{
    public function __construct(
        private SocialPort|false|null $social = null,
        private ActorResolver|false|null $actors = null,
        private ScopeProjector|false|null $projector = null,
        private PostMetaService|false|null $meta = null,
        private SocialEvents|false|null $events = null,
    ) {}

    /** @param list<string>|null $depictedStudentIds */
    public function handle(
        string $authorUserId,
        string $sourcePostRef,
        ?string $schoolId = null,
        ?string $body = null,
        ?array $depictedStudentIds = null,
        ?string $aboutStudentId = null,
        bool $asServiceActor = true,
    ): PostPromotion {
        RuntimeOwnerAdmission::resolveCollaborator($this->actors, ActorResolver::class)->resolve(userId: $authorUserId, schoolId: $schoolId, asServiceActor: $asServiceActor);
        if ($schoolId === null) {
            throw new SocialGateException('Promotion requires a school context.');
        }

        RuntimeOwnerAdmission::requireFor('community.application.posts.promotepost.handle', 'community');

        return DB::transaction(function () use ($authorUserId, $sourcePostRef, $schoolId, $body, $depictedStudentIds, $aboutStudentId): PostPromotion {
            RuntimeOwnerAdmission::resolveCollaborator($this->meta, PostMetaService::class)->assertPublicationMetadata(
                schoolId: $schoolId, aboutStudentId: $aboutStudentId,
                depictedStudentIds: $depictedStudentIds, isPublic: true,
            );

            return PostPromotion::query()->create([
                'school_id' => $schoolId, 'author_user_id' => $authorUserId,
                'source_post_ref' => $sourcePostRef, 'body' => $body,
                'about_student_id' => $aboutStudentId, 'depicted_student_ids' => $depictedStudentIds,
            ]);
        });
    }

    public function confirm(string $promotionId, string $confirmedBy): PostMeta
    {
        RuntimeOwnerAdmission::requireFor('community.application.posts.promotepost.confirm', 'community');

        return DB::transaction(function () use ($promotionId, $confirmedBy): PostMeta {
            $promotion = PostPromotion::query()->lockForUpdate()->findOrFail($promotionId);
            $actor = RuntimeOwnerAdmission::resolveCollaborator($this->actors, ActorResolver::class)->resolve(userId: $confirmedBy, schoolId: $promotion->school_id, asServiceActor: true);
            if ($actor->isMinor()) {
                throw new SocialGateException('Promotion requires confirmation by an authorized adult.');
            }
            if ($promotion->sockit_post_ref !== null) {
                return PostMeta::query()->where('sockit_post_ref', $promotion->sockit_post_ref)->firstOrFail();
            }
            if ($promotion->author_user_id === null) {
                throw new SocialGateException('An erased promotion cannot be confirmed.');
            }
            RuntimeOwnerAdmission::resolveCollaborator($this->meta, PostMetaService::class)->assertPublicationMetadata(
                schoolId: $promotion->school_id, aboutStudentId: $promotion->about_student_id,
                depictedStudentIds: $promotion->depicted_student_ids, isPublic: true,
            );
            $privacy = RuntimeOwnerAdmission::resolveCollaborator($this->projector, ScopeProjector::class)->project(
                surface: SocialSurface::SchoolPublic, ageBand: $actor->ageBand,
                requestedScope: SocialScope::Public,
            );
            $postRef = RuntimeOwnerAdmission::resolveCollaborator($this->social, SocialPort::class)->publish(
                authorUserId: $confirmedBy, surface: SocialSurface::SchoolPublic,
                privacy: $privacy, body: $promotion->body, status: PostPublicationStatus::Published,
            );
            $meta = RuntimeOwnerAdmission::resolveCollaborator($this->meta, PostMetaService::class)->createWithPost(
                sockitPostRef: $postRef->ref, schoolId: $promotion->school_id,
                kind: PostMetaKind::News, aboutStudentId: $promotion->about_student_id,
                depictedStudentIds: $promotion->depicted_student_ids, sourcePostRef: $promotion->source_post_ref,
            );
            $promotion->update([
                'sockit_post_ref' => $postRef->ref, 'confirmed_by' => $confirmedBy, 'confirmed_at' => now(),
                'body' => null,
            ]);
            RuntimeOwnerAdmission::resolveCollaborator($this->events, SocialEvents::class)->publish(
                class: PostPromoted::class,
                payload: ['post_ref' => $postRef->ref, 'source_post_ref' => $promotion->source_post_ref,
                    'school_id' => $promotion->school_id, 'status' => PostPublicationStatus::Published->value],
                actorId: $confirmedBy,
            );

            return $meta;
        });
    }
}
