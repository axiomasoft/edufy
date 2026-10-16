<?php

declare(strict_types=1);

namespace Social\Infrastructure\Drivers;

use Illuminate\Support\Str;
use Social\Application\Ports\Platform\ErasurePortResult;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\PrivacyDescriptor;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialPostRef;
use Social\Contracts\SocialSurface;
use Social\Infrastructure\Composition\FakeDriverGuard;
use Social\Infrastructure\Composition\OwnerAdmission;

final class FakeSocialDriver implements SocialPort
{
    /** @var array<string, array{author_id: string, body: ?string, status: string, surface: string, privacy: array<string, mixed>}> */
    public array $posts = [];

    /** @var array<string, list<string>> */
    public array $groupMembers = [];

    public int $publishCallCount = 0;

    public function publish(
        string $authorUserId,
        SocialSurface $surface,
        PrivacyDescriptor $privacy,
        ?string $body = null,
        PostPublicationStatus $status = PostPublicationStatus::Published,
    ): SocialPostRef {
        FakeDriverGuard::assertAllowed();
        $this->publishCallCount++;
        $ref = (string) Str::uuid7();
        $this->posts[$ref] = [
            'author_id' => $authorUserId,
            'body' => $body,
            'status' => $status->value,
            'surface' => $surface->value,
            'privacy' => $privacy->toContractArray(),
        ];

        return new SocialPostRef(ref: $ref);
    }

    public function hydrate(array $postRefs, string $viewerUserId): array
    {
        FakeDriverGuard::assertAllowed();
        unset($viewerUserId);

        return array_values(array_map(
            fn (string $ref): array => [
                'ref' => $ref,
                'body' => $this->posts[$ref]['body'] ?? null,
                'status' => $this->posts[$ref]['status'] ?? 'missing',
            ],
            array_filter($postRefs, fn (string $ref): bool => isset($this->posts[$ref])),
        ));
    }

    public function publicPostRefs(array $postRefs): array
    {
        FakeDriverGuard::assertAllowed();

        return array_values(array_filter($postRefs, fn (string $ref): bool => ($this->posts[$ref]['status'] ?? null) === PostPublicationStatus::Published->value
            && ($this->posts[$ref]['privacy']['scope'] ?? null) === 'public'));
    }

    public function joinGroup(SocialGroupRef $groupRef, string $userId): void
    {
        FakeDriverGuard::assertAllowed();
        $this->groupMembers[$groupRef->ref] ??= [];
        $this->groupMembers[$groupRef->ref][] = $userId;
        $this->groupMembers[$groupRef->ref] = array_values(array_unique($this->groupMembers[$groupRef->ref]));
    }

    public function leaveGroup(SocialGroupRef $groupRef, string $userId): void
    {
        FakeDriverGuard::assertAllowed();
        $this->groupMembers[$groupRef->ref] = array_values(array_filter(
            $this->groupMembers[$groupRef->ref] ?? [],
            static fn (string $memberId): bool => $memberId !== $userId,
        ));
    }

    public function hide(SocialPostRef $postRef): void
    {
        FakeDriverGuard::assertAllowed();
        if (isset($this->posts[$postRef->ref])) {
            $this->posts[$postRef->ref]['status'] = PostPublicationStatus::Hidden->value;
        }
    }

    public function restore(SocialPostRef $postRef): void
    {
        FakeDriverGuard::assertAllowed();
        if (isset($this->posts[$postRef->ref])) {
            $this->posts[$postRef->ref]['status'] = PostPublicationStatus::Published->value;
        }
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        FakeDriverGuard::assertAllowed();
        OwnerAdmission::require('community.infrastructure.drivers.fakesocialdriver.erase');
        unset($subjectUserId);

        return new ErasurePortResult(
            implemented: false,
            success: false,
            failureReason: 'FakeSocialDriver does not implement SocKit content erasure.',
        );
    }
}
