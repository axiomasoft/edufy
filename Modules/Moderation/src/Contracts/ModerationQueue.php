<?php

declare(strict_types=1);

namespace Moderation\Contracts;

interface ModerationQueue
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function enqueueHeldWithoutCase(array $payload): string;

    /** @param array<string, mixed> $payload */
    public function resolve(string $heldId, string $verdict, ?string $actorId, array $payload = []): void;

    /** @return list<string> */
    public function overdueHeldIds(int $slaHours): array;
}
