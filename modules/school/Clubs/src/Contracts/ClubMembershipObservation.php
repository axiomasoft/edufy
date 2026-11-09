<?php

declare(strict_types=1);

namespace Clubs\Contracts;

/** Read-only access for the membership FSM to the writer's current, locally revalidated observation. */
interface ClubMembershipObservation
{
    public function prepared(): bool;

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function guard(string $edge, array $subject, array $payload): bool;

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function policy(string $edge, ?string $actorId, array $subject, array $payload): bool;
}
