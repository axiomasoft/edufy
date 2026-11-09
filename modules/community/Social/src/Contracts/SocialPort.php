<?php

declare(strict_types=1);

namespace Social\Contracts;

use Social\Application\Ports\Platform\ErasurePortResult;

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
