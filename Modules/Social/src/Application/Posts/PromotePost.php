<?php

declare(strict_types=1);

namespace Social\Application\Posts;

use Illuminate\Support\Facades\DB;
use Social\Application\Privacy\ScopeProjector;
use Social\Application\Resolvers\ActorResolver;
use Social\Application\SocialEvents;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Events\PostPromoted;
use Social\Domain\Models\PostMeta;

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
    ): PostMeta {
        $actor = $this->actors->resolve(userId: $authorUserId, schoolId: $schoolId, asServiceActor: $asServiceActor);
        $privacy = $this->projector->project(
            surface: SocialSurface::SchoolPublic,
            ageBand: $actor->ageBand,
            requestedScope: SocialScope::Public,
        );

        $studentIds = array_values(array_unique(array_filter([
            ...($depictedStudentIds ?? []),
            $aboutStudentId,
        ])));

        if ($studentIds !== []) {
            $this->meta->assertMediaPublicationConsents(studentIds: $studentIds, schoolId: $schoolId);
        }

        return DB::transaction(function () use (
            $authorUserId,
            $sourcePostRef,
            $schoolId,
            $body,
            $privacy,
            $depictedStudentIds,
            $aboutStudentId,
        ): PostMeta {
            $postRef = $this->social->publish(
                authorUserId: $authorUserId,
                surface: SocialSurface::SchoolPublic,
                privacy: $privacy,
                body: $body,
                status: PostPublicationStatus::Pending,
            );

            $meta = $this->meta->createWithPost(
                sockitPostRef: $postRef->ref,
                schoolId: $schoolId,
                kind: PostMetaKind::News,
                aboutStudentId: $aboutStudentId,
                depictedStudentIds: $depictedStudentIds,
                sourcePostRef: $sourcePostRef,
            );

            $this->events->publish(
                class: PostPromoted::class,
                payload: [
                    'post_ref' => $postRef->ref,
                    'source_post_ref' => $sourcePostRef,
                    'school_id' => $schoolId,
                    'status' => PostPublicationStatus::Pending->value,
                ],
                actorId: $authorUserId,
            );

            return $meta;
        });
    }
}
