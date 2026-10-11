<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Illuminate\Support\Facades\DB;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Prescreen\VerdictMapper;
use Moderation\Contracts\ModerationQueue;
use Moderation\Infrastructure\Composition\OwnerAdmission;

final readonly class ResolveHeldContent
{
    public function __construct(
        private ModerationQueue|false|null $queue = null,
        private VerdictMapper|false|null $mapper = null,
        private PrescreenDecisions|false|null $decisions = null,
    ) {}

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
        // C5.1: the held row and the verdict of the product object revision complete in one transaction.
        DB::transaction(function () use ($heldId, $mapped, $actorId): void {
            OwnerAdmission::resolve($this->queue, ModerationQueue::class)->resolve(heldId: $heldId, verdict: $mapped['state'], actorId: $actorId, payload: $mapped);
            OwnerAdmission::resolve($this->decisions, PrescreenDecisions::class)->completeHeld(heldId: $heldId, allowed: $mapped['state'] === 'published', actorId: $actorId);
        });

        return $mapped;
    }
}
