<?php

declare(strict_types=1);

namespace Social\Application\Posts;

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
        private SocialPort $social,
        private ActorResolver $actors,
        private ScopeProjector $projector,
        private PostMetaService $meta,
        private SocialEvents $events,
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
        $this->actors->resolve(userId: $authorUserId, schoolId: $schoolId, asServiceActor: $asServiceActor);
        if ($schoolId === null) {
            throw new SocialGateException('Promotion requires a school context.');
        }

        return DB::transaction(function () use ($authorUserId, $sourcePostRef, $schoolId, $body, $depictedStudentIds, $aboutStudentId): PostPromotion {
            $this->meta->assertPublicationMetadata(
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
        return DB::transaction(function () use ($promotionId, $confirmedBy): PostMeta {
            $promotion = PostPromotion::query()->lockForUpdate()->findOrFail($promotionId);
            $actor = $this->actors->resolve(userId: $confirmedBy, schoolId: $promotion->school_id, asServiceActor: true);
            if ($actor->isMinor()) {
                throw new SocialGateException('Promotion requires confirmation by an authorized adult.');
            }
            if ($promotion->sockit_post_ref !== null) {
                return PostMeta::query()->where('sockit_post_ref', $promotion->sockit_post_ref)->firstOrFail();
            }
            if ($promotion->author_user_id === null) {
                throw new SocialGateException('An erased promotion cannot be confirmed.');
            }
            $this->meta->assertPublicationMetadata(
                schoolId: $promotion->school_id, aboutStudentId: $promotion->about_student_id,
                depictedStudentIds: $promotion->depicted_student_ids, isPublic: true,
            );
            $privacy = $this->projector->project(
                surface: SocialSurface::SchoolPublic, ageBand: $actor->ageBand,
                requestedScope: SocialScope::Public,
            );
            $postRef = $this->social->publish(
                authorUserId: $confirmedBy, surface: SocialSurface::SchoolPublic,
                privacy: $privacy, body: $promotion->body, status: PostPublicationStatus::Published,
            );
            $meta = $this->meta->createWithPost(
                sockitPostRef: $postRef->ref, schoolId: $promotion->school_id,
                kind: PostMetaKind::News, aboutStudentId: $promotion->about_student_id,
                depictedStudentIds: $promotion->depicted_student_ids, sourcePostRef: $promotion->source_post_ref,
            );
            $promotion->update([
                'sockit_post_ref' => $postRef->ref, 'confirmed_by' => $confirmedBy, 'confirmed_at' => now(),
                'body' => null,
            ]);
            $this->events->publish(
                class: PostPromoted::class,
                payload: ['post_ref' => $postRef->ref, 'source_post_ref' => $promotion->source_post_ref,
                    'school_id' => $promotion->school_id, 'status' => PostPublicationStatus::Published->value],
                actorId: $confirmedBy,
            );

            return $meta;
        });
    }
}
