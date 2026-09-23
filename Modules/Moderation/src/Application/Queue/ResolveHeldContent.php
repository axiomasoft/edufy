<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Moderation\Application\Prescreen\VerdictMapper;
use Moderation\Contracts\ModerationQueue;

final readonly class ResolveHeldContent
{
    public function __construct(private ModerationQueue $queue, private VerdictMapper $mapper) {}

    /**
     * @param  array<string, mixed>  $resolution
     * @return array<string, mixed>
     */
    public function execute(string $heldId, array $resolution, ?string $actorId): array
    {
        $mapped = $this->mapper->mapResolution(
            resolution: $resolution,
            originalBody: is_string($resolution['original_body'] ?? null) ? $resolution['original_body'] : '',
        );
        $this->queue->resolve(heldId: $heldId, verdict: $mapped['state'], actorId: $actorId, payload: $mapped);

        return $mapped;
    }
}
