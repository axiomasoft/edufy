<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Community\PostPublicationStatus;
use Showcase\Application\Ports\Community\PrivacyDescriptor;
use Showcase\Application\Ports\Community\SocialGroupRef;
use Showcase\Application\Ports\Community\SocialPort;
use Showcase\Application\Ports\Community\SocialPostRef;
use Showcase\Application\Ports\Community\SocialSurface;
use Showcase\Application\Ports\Platform\ErasurePortResult;

/** A2.5: community capability is not available in the public service until pending:C5.2; every call throws before any SQL/IO. */
final class CommunitySocialPort implements SocialPort
{
    public function publish(
        string $authorUserId,
        SocialSurface $surface,
        PrivacyDescriptor $privacy,
        ?string $body = null,
        PostPublicationStatus $status = PostPublicationStatus::Published,
    ): SocialPostRef {
        throw new CapabilityUnavailable('public.community.social_port.publish', 'community', 'pending:C5.2');
    }

    public function hydrate(array $postRefs, string $viewerUserId): array
    {
        throw new CapabilityUnavailable('public.community.social_port.hydrate', 'community', 'pending:C5.2');
    }

    public function publicPostRefs(array $postRefs): array
    {
        throw new CapabilityUnavailable('public.community.social_port.publicPostRefs', 'community', 'pending:C5.2');
    }

    public function joinGroup(SocialGroupRef $groupRef, string $userId): void
    {
        throw new CapabilityUnavailable('public.community.social_port.joinGroup', 'community', 'pending:C5.2');
    }

    public function leaveGroup(SocialGroupRef $groupRef, string $userId): void
    {
        throw new CapabilityUnavailable('public.community.social_port.leaveGroup', 'community', 'pending:C5.2');
    }

    public function hide(SocialPostRef $postRef): void
    {
        throw new CapabilityUnavailable('public.community.social_port.hide', 'community', 'pending:C5.2');
    }

    public function restore(SocialPostRef $postRef): void
    {
        throw new CapabilityUnavailable('public.community.social_port.restore', 'community', 'pending:C5.2');
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        throw new CapabilityUnavailable('public.community.social_port.erase', 'community', 'pending:C5.2');
    }
}
