<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Clients\Community;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Showcase\Application\Ports\Community\NewsFeed;
use Showcase\Application\Ports\Community\SocialPort;

/** Both read ports use community's live public-post confirmation, never local Social storage. */
final readonly class HttpPublicPosts implements NewsFeed, SocialPort
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function hydrate(array $postRefs, string $viewerUserId): array
    {
        // An empty explicit selection must not turn into the owner's school news selector.
        if ($postRefs === []) {
            return [];
        }

        return $this->read($this->tenant->key()->storedId(), $postRefs, $viewerUserId, 'social_port.hydrate')['posts'];
    }

    public function publicPostRefs(array $postRefs): array
    {
        if ($postRefs === []) {
            return [];
        }

        return $this->read($this->tenant->key()->storedId(), $postRefs, null, 'social_port.publicPostRefs')['refs'];
    }

    public function newsPostRefs(string $schoolId): array
    {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));

        return $this->read($schoolId, [], null, 'news_feed.newsPostRefs')['refs'];
    }

    private function read(?string $schoolId, array $postRefs, ?string $viewerId, string $capability): array
    {
        $reply = $this->client->call('community.public_posts.read', [
            'school_id' => $schoolId, 'post_refs' => $postRefs, 'viewer_id' => $viewerId,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'community',
            'id' => $schoolId, 'purpose' => 'public_posts.read',
        ]));
        $data = $reply->data['result'] ?? null;
        if (! $reply->ok() || $reply->pending() || ! is_array($data)
            || ! is_array($data['refs'] ?? null) || ! is_array($data['posts'] ?? null)) {
            throw new CapabilityUnavailable('public.community.'.$capability, 'community',
                'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }
        // Bodies must belong to both the requested selection and the owner's current public refs.
        if (($postRefs !== [] && array_diff($data['refs'], $postRefs) !== [])
            || ($viewerId === null && $data['posts'] !== [])) {
            throw new CapabilityUnavailable('public.community.'.$capability, 'community', 'wire:contract_violation:unknown');
        }
        foreach ($data['posts'] as $post) {
            if (! in_array($post['ref'], $data['refs'], true) || $post['status'] !== 'published') {
                throw new CapabilityUnavailable('public.community.'.$capability, 'community', 'wire:contract_violation:unknown');
            }
        }

        return $data;
    }
}
