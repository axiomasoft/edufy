<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Moderation\Application\Prescreen\VerdictMapper;
use Moderation\Contracts\ModerationQueue;
use Moderation\Infrastructure\Composition\OwnerAdmission;

final readonly class ResolveHeldContent
{
    public function __construct(private ModerationQueue|false|null $queue = null, private VerdictMapper|false|null $mapper = null) {}

    /**
     * @param  array<string, mixed>  $resolution
     * @return array<string, mixed>
     */
    public function execute(string $heldId, array $resolution, ?string $actorId): array
    {
        $mapped = OwnerAdmission::resolve($this->mapper, VerdictMapper::class)->mapResolution(
            resolution: $resolution,
            originalBody: is_string($resolution['original_body'] ?? null) ? $resolution['original_body'] : '',
        );
        OwnerAdmission::resolve($this->queue, ModerationQueue::class)->resolve(heldId: $heldId, verdict: $mapped['state'], actorId: $actorId, payload: $mapped);

        return $mapped;
    }
}
