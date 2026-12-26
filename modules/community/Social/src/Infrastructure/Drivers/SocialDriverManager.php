<?php

declare(strict_types=1);

namespace Social\Infrastructure\Drivers;

use LogicException;
use Social\Application\Ports\Platform\ErasurePortResult;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\PrivacyDescriptor;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialPostRef;
use Social\Contracts\SocialSurface;
use Social\Infrastructure\Composition\FakeDriverGuard;
use Social\Infrastructure\Composition\OwnerAdmission;
use Social\Infrastructure\SocKit\SocKitSocialDriver;

final readonly class SocialDriverManager implements SocialPort
{
    public function __construct(private FakeSocialDriver|false|null $fake = null) {}

    public function publish(
        string $authorUserId,
        SocialSurface $surface,
        PrivacyDescriptor $privacy,
        ?string $body = null,
        PostPublicationStatus $status = PostPublicationStatus::Published,
    ): SocialPostRef {
        return $this->resolve()->publish(
            authorUserId: $authorUserId,
            surface: $surface,
            privacy: $privacy,
            body: $body,
            status: $status,
        );
    }

    public function hydrate(array $postRefs, string $viewerUserId): array
    {
        return $this->resolve()->hydrate(postRefs: $postRefs, viewerUserId: $viewerUserId);
    }

    public function publicPostRefs(array $postRefs): array
    {
        return $this->resolve()->publicPostRefs(postRefs: $postRefs);
    }

    public function joinGroup(SocialGroupRef $groupRef, string $userId): void
    {
        $this->resolve()->joinGroup(groupRef: $groupRef, userId: $userId);
    }

    public function leaveGroup(SocialGroupRef $groupRef, string $userId): void
    {
        $this->resolve()->leaveGroup(groupRef: $groupRef, userId: $userId);
    }

    public function hide(SocialPostRef $postRef): void
    {
        $this->resolve()->hide(postRef: $postRef);
    }

    public function restore(SocialPostRef $postRef): void
    {
        $this->resolve()->restore(postRef: $postRef);
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        OwnerAdmission::require('community.infrastructure.drivers.socialdrivermanager.erase');
        $driver = config(key: 'social.driver');
        $driverName = is_string($driver) ? $driver : '';
        if ($driverName === '') {
            return new ErasurePortResult(
                implemented: false,
                success: false,
                failureReason: 'driver_not_configured',
            );
        }

        return $this->resolve()->erase(subjectUserId: $subjectUserId);
    }

    private function resolve(): SocialPort
    {
        $driver = config(key: 'social.driver');
        $driverName = is_string($driver) ? $driver : '';

        if ($driverName === 'fake') {
            FakeDriverGuard::assertAllowed();
        }

        return match ($driverName) {
            'sockit' => app(SocKitSocialDriver::class),
            'fake' => OwnerAdmission::resolve($this->fake, FakeSocialDriver::class),
            '' => throw new LogicException('Social contour driver is not configured. Production rollout of social surfaces is blocked until a real driver is registered.'),
            default => throw new LogicException("Social driver [{$driverName}] is not registered."),
        };
    }
}
