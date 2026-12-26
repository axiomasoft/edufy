<?php

declare(strict_types=1);

namespace Social\Application\Posts;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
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
        private SocialPort|false|null $social = null,
        private ActorResolver|false|null $actors = null,
        private ScopeProjector|false|null $projector = null,
        private PostMetaService|false|null $meta = null,
        private SocialEvents|false|null $events = null,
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
        $actor = RuntimeOwnerAdmission::resolveCollaborator($this->actors, ActorResolver::class)->resolve(userId: $authorUserId, schoolId: $schoolId, asServiceActor: $asServiceActor);
        $privacy = RuntimeOwnerAdmission::resolveCollaborator($this->projector, ScopeProjector::class)->project(
            surface: $surface,
            ageBand: $actor->ageBand,
            requestedScope: $requestedScope,
            contourLevel: $contourLevel,
            groupId: $groupId,
        );

        $this->assertMinorSurfacePolicy(actor: $actor, surface: $surface);

        RuntimeOwnerAdmission::requireFor('community.application.posts.publishpost.handle', 'community');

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
            RuntimeOwnerAdmission::resolveCollaborator($this->meta, PostMetaService::class)->assertPublicationMetadata(
                schoolId: $schoolId, aboutStudentId: $aboutStudentId,
                depictedStudentIds: $depictedStudentIds,
                isPublic: $privacy->scope === SocialScope::Public,
            );
            $postRef = RuntimeOwnerAdmission::resolveCollaborator($this->social, SocialPort::class)->publish(
                authorUserId: $authorUserId,
                surface: $surface,
                privacy: $privacy,
                body: $body,
                status: PostPublicationStatus::Published,
            );

            $meta = RuntimeOwnerAdmission::resolveCollaborator($this->meta, PostMetaService::class)->createWithPost(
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

            RuntimeOwnerAdmission::resolveCollaborator($this->events, SocialEvents::class)->publish(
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
