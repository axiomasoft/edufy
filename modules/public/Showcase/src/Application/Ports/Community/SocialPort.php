<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

use Showcase\Application\Ports\Platform\ErasurePortResult;

/** Local consumer copy of Social/Contracts/SocialPort (owner: community); disposition pending:C5.2 (A2.5). */
interface SocialPort
{
    public function publish(
        string $authorUserId,
        SocialSurface $surface,
        PrivacyDescriptor $privacy,
        ?string $body = null,
        PostPublicationStatus $status = PostPublicationStatus::Published,
    ): SocialPostRef;

    /**
     * @param  list<string>  $postRefs
     * @return list<array{ref: string, body: ?string, status: string}>
     */
    public function hydrate(array $postRefs, string $viewerUserId): array;

    /** @param list<string> $postRefs
     * @return list<string> Published posts whose effective package visibility is public.
     */
    public function publicPostRefs(array $postRefs): array;

    public function joinGroup(SocialGroupRef $groupRef, string $userId): void;

    public function leaveGroup(SocialGroupRef $groupRef, string $userId): void;

    public function hide(SocialPostRef $postRef): void;

    public function restore(SocialPostRef $postRef): void;

    public function erase(string $subjectUserId): ErasurePortResult;
}
