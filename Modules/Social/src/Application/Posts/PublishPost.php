<?php

declare(strict_types=1);

namespace Social\Application\Posts;

use Illuminate\Support\Facades\DB;
use Social\Application\Privacy\ScopeProjector;
use Social\Application\Resolvers\ActorResolver;
use Social\Application\Resolvers\ResolvedActor;
use Social\Application\SocialEvents;
use Social\Application\SocialGateException;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Events\PostPublished;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PostMeta;

final readonly class PublishPost
{
    public function __construct(
        private SocialPort $social,
        private ActorResolver $actors,
        private ScopeProjector $projector,
        private PostMetaService $meta,
        private SocialEvents $events,
    ) {}

    /**
     * @param  list<string>|null  $depictedStudentIds
     * @param  list<array{id: string, text: string}>|null  $pollOptions
     */
    public function handle(
        string $authorUserId,
        SocialSurface $surface,
        ?string $schoolId = null,
        ?string $body = null,
        ?SocialScope $requestedScope = null,
        ?string $contourLevel = null,
        ?string $groupId = null,
        PostMetaKind $kind = PostMetaKind::Post,
        ?string $aboutStudentId = null,
        ?array $depictedStudentIds = null,
        ?string $aiTaskId = null,
        bool $asServiceActor = false,
        ?string $pollQuestion = null,
        ?array $pollOptions = null,
        bool $pollMultiple = false,
    ): PostMeta {
        $actor = $this->actors->resolve(userId: $authorUserId, schoolId: $schoolId, asServiceActor: $asServiceActor);
        $privacy = $this->projector->project(
            surface: $surface,
            ageBand: $actor->ageBand,
            requestedScope: $requestedScope,
            contourLevel: $contourLevel,
            groupId: $groupId,
        );

        $this->assertMinorSurfacePolicy(actor: $actor, surface: $surface);

        return DB::transaction(function () use (
            $authorUserId,
            $surface,
            $schoolId,
            $body,
            $privacy,
            $kind,
            $aboutStudentId,
            $depictedStudentIds,
            $aiTaskId,
            $pollQuestion,
            $pollOptions,
            $pollMultiple,
        ): PostMeta {
            $this->meta->assertPublicationMetadata(
                schoolId: $schoolId, aboutStudentId: $aboutStudentId,
                depictedStudentIds: $depictedStudentIds,
                isPublic: $privacy->scope === SocialScope::Public,
            );
            $postRef = $this->social->publish(
                authorUserId: $authorUserId,
                surface: $surface,
                privacy: $privacy,
                body: $body,
                status: PostPublicationStatus::Published,
            );

            $meta = $this->meta->createWithPost(
                sockitPostRef: $postRef->ref,
                schoolId: $schoolId,
                kind: $kind,
                aboutStudentId: $aboutStudentId,
                depictedStudentIds: $depictedStudentIds,
                aiTaskId: $aiTaskId,
            );

            if ($kind === PostMetaKind::Poll && $pollQuestion !== null && $pollOptions !== null) {
                Poll::query()->create([
                    'sockit_post_ref' => $postRef->ref,
                    'question' => $pollQuestion,
                    'options' => $pollOptions,
                    'multiple' => $pollMultiple,
                ]);
            }

            $this->events->publish(
                class: PostPublished::class,
                payload: [
                    'post_ref' => $postRef->ref,
                    'surface' => $surface->value,
                    'school_id' => $schoolId,
                ],
                actorId: $authorUserId,
            );

            return $meta;
        });
    }

    private function assertMinorSurfacePolicy(ResolvedActor $actor, SocialSurface $surface): void
    {
        if (! $actor->isMinor()) {
            return;
        }

        if (in_array($surface, [SocialSurface::SchoolPublic, SocialSurface::PlatformAnnouncements], true)) {
            throw new SocialGateException('Minors cannot publish on public or platform surfaces.');
        }
    }
}
