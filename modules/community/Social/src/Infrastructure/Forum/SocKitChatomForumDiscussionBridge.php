<?php

declare(strict_types=1);

namespace Social\Infrastructure\Forum;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\FindMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Social\Infrastructure\SocKit\SocKitWireBoundary;
use SocKit\Errors\Exceptions\SocKitException;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Contracts\ContentSafety;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\PostView;
use SocKit\Posts\Enums\PublicationState;
use SocKit\Posts\Enums\SafetyDecision;
use SocKit\Posts\Posts;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

final readonly class SocKitChatomForumDiscussionBridge
{
    public function __construct(
        private Posts $posts,
        private ContentSafety $moderation,
        private SpaceTransactions $transactions,
        private ForumOperations $forum,
        private ForumTopicReadRepository $topics,
        private ForumTopicStoreRepository $topicStore,
        private ActorDirectory $actors,
        private Members $members,
        private Messages $messages,
        private ViewerMessageReader $history,
    ) {}

    /** @return Page<MessageView> */
    public function read(OperationHandle $viewer, ResourceRef $post, ?string $cursor = null, int $limit = 50): Page
    {
        return $this->withVisibleParent($viewer, $post, function (?ForumTopic $topic, string $slug, SpaceId $space, ActorRef $actor) use ($cursor, $limit): Page {
            if ($topic === null) {
                return new Page([]);
            }

            return $this->history->history(new ViewerMessageHistory($space, $this->seat($space, $topic, $actor), $actor, cursor: $cursor, limit: $limit));
        });
    }

    public function comment(OperationHandle $viewer, ResourceRef $post, string $body, ?string $clientMessageId = null): MessageId
    {
        if ($clientMessageId !== null && ($clientMessageId === '' || strlen($clientMessageId) > 128)) {
            throw new InvalidArgumentException('The forum comment client ID must be 1 to 128 bytes.');
        }

        return $this->withVisibleParent($viewer, $post, function (?ForumTopic $topic, string $slug, SpaceId $space, ActorRef $actor) use ($body, $clientMessageId): MessageId {
            if ($topic === null) {
                $author = $this->actors->resolve($actor);
                $topic = $this->forum->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand($slug, $author, body: $body));
                $this->topicStore->update($topic, ['seo_meta' => [
                    'edufy_discussion' => $slug, 'owner_id' => $actor->id, 'first_client_id' => $clientMessageId,
                    'first_content_hash' => hash('sha256', $body),
                ]]);

                return MessageId::from((string) $topic->first_message_id);
            }

            if ($clientMessageId !== null && $topic->seo_meta['owner_id'] === $actor->id
                && ($topic->seo_meta['first_client_id'] ?? null) === $clientMessageId) {
                if ($topic->seo_meta['first_content_hash'] !== hash('sha256', $body)) {
                    throw new AuthorizationException('forum.comment_intent_conflict');
                }

                return MessageId::from((string) $topic->first_message_id);
            }

            return $this->messages->send(new SendMessage($this->seat($space, $topic, $actor), $actor,
                MessageDocument::fromPlainText($body), $space, $clientMessageId))->message->id;
        }, $body);
    }

    /** @template T
     * @param  Closure(?ForumTopic, string, SpaceId, ActorRef): T  $useTopic
     * @return T
     */
    private function withVisibleParent(OperationHandle $viewer, ResourceRef $post, Closure $useTopic, ?string $comment = null): mixed
    {
        SocKitWireBoundary::outsideTransaction();
        $surface = $viewer->surface;
        $school = $surface->host->value;
        $actor = $viewer->actor->actor;
        if ($post->kind !== ResourceKind::Post || $surface->panel->value !== 'edufy.social' || ! $post->panel->equals($surface->panel)
            || $surface->host->type !== 'school' || $viewer->actor->installation->id !== $school
            || $actor?->type !== 'account' || ! Str::isUuid($post->id)) {
            throw new AuthorizationException('forum.parent_not_visible');
        }

        $space = SpaceId::from('forum');
        $db = $this->transactions->connection($space);
        $identity = ['panel' => $surface->panel->value, 'installation' => $school, 'host_type' => 'school', 'host_key' => $school];
        $surfaceRow = $db->table('soc_surface_instances')->where($identity)->where([
            'kind' => $surface->kind->value, 'incarnation' => $surface->incarnation->value,
        ]);
        $generation = $surfaceRow->where('lifecycle', 'live')->value('privacy_generation');

        if ($generation === null) {
            throw new AuthorizationException('forum.parent_not_visible');
        }
        $visible = $this->visibleParent($viewer, $post);
        if ($comment !== null) {
            if ($this->moderation->assess($viewer,
                new PostCommand($surface, $comment, resource: $post, reason: 'forum.comment'))->decision !== SafetyDecision::Allow) {
                throw new AuthorizationException('forum.comment_prescreen_denied');
            }

            // Membership can change without altering either local revision. The viewer read may call School.
            $this->visibleParent($viewer, $post);
        }

        return $this->transactions->run($space, function () use ($db, $surfaceRow, $generation, $identity, $visible, $surface, $post, $school, $space, $actor, $useTopic): mixed {
            // Keep the same lock order as SocKit mutations and fence local changes through the forum write.
            $current = $surfaceRow->sharedLock()->first(['privacy_generation']);
            $parent = $db->table('soc_posts')->where($identity)->where([
                'id' => $post->id, 'surface_kind' => $surface->kind->value, 'surface_incarnation' => $surface->incarnation->value,
                'revision' => $visible->revision->value, 'visibility' => 'visible', 'content_state' => 'retained',
                'publication_state' => 'published',
            ])->lockForUpdate()->first(['id']);
            if ($current === null || $current->privacy_generation !== $generation || $parent === null) {
                throw new AuthorizationException('forum.parent_not_visible');
            }

            $slug = 'edufy-discussion-'.hash('sha256', $school.':'.$post->id);
            $topic = $this->topics->findBySlug($slug);
            if ($topic !== null && ($topic->seo_meta['edufy_discussion'] ?? null) !== $slug) {
                throw new AuthorizationException('forum.topic_binding_invalid');
            }

            return $useTopic($topic, $slug, $space, ActorRef::of('account', $actor->id));
        });
    }

    private function visibleParent(OperationHandle $viewer, ResourceRef $post): PostView
    {
        try {
            $visible = $this->posts->read($viewer, $post);
        } catch (SocKitException) {
            throw new AuthorizationException('forum.parent_not_visible');
        }
        if ($visible->publication !== PublicationState::Published) {
            throw new AuthorizationException('forum.parent_not_visible');
        }

        return $visible;
    }

    private function seat(SpaceId $space, ForumTopic $topic, ActorRef $actor): ChannelId
    {
        $channel = ChannelId::from($topic->channel_id);
        $member = $this->members->find(new FindMember($channel, $actor, $space));
        if ($member === null || $member->leftAt !== null) {
            $owner = ActorRef::of('account', $topic->seo_meta['owner_id']);
            $this->members->add(new AddMember($channel, $actor, actor: $owner, space: $space));
        }

        return $channel;
    }
}
