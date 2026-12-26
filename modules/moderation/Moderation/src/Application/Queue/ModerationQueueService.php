<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Str;
use Moderation\Contracts\ModerationQueue;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;

final readonly class ModerationQueueService implements ModerationQueue
{
    public function enqueueHeldWithoutCase(array $payload): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.moderationqueueservice.enqueueHeldWithoutCase', 'moderation');

        return ModelSnapshot::scalarKeyString(model: HeldContent::query()->create([
            'school_id' => $payload['school_id'] ?? null,
            'surface' => $payload['surface'] ?? 'unknown',
            'content_ref' => $payload['content_ref'] ?? 'unknown',
            'body' => $payload['body'] ?? '',
            'original_body' => $payload['original_body'] ?? ($payload['body'] ?? ''),
            'request_id' => $payload['request_id'] ?? (string) Str::uuid7(),
            'case_id' => null,
            'status' => HeldContentStatus::Held,
            'minor_surface' => ($payload['minor_surface'] ?? true) === true,
        ]));
    }

    /** @param array<string, mixed> $payload */
    public function resolve(string $heldId, string $verdict, ?string $actorId, array $payload = []): void
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.moderationqueueservice.resolve', 'moderation');
        $held = HeldContent::query()->whereKey($heldId)->where('status', HeldContentStatus::Held)->lockForUpdate()->firstOrFail();
        $held->forceFill([
            'status' => HeldContentStatus::Resolved,
            'resolved_by' => $actorId,
            'resolved_at' => now('UTC'),
            'body' => is_string($payload['published_body'] ?? null) ? $payload['published_body'] : $held->body,
        ])->save();
    }

    public function overdueHeldIds(int $slaHours): array
    {
        $threshold = now('UTC')->subHours($slaHours);

        RuntimeOwnerAdmission::requireFor('moderation.application.queue.moderationqueueservice.overdueHeldIds', 'moderation');

        return ModelSnapshot::stringList(HeldContent::query()
            ->where('status', HeldContentStatus::Held)
            ->where('created_at', '<', $threshold)
            ->pluck('id')
            ->all());
    }
}
