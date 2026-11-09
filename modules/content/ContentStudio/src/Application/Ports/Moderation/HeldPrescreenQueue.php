<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Moderation;

/** Moderation consumer port: enqueue a held-without-case prescreen request through Infrastructure/Clients/Moderation instead of directly using Moderation Application/Prescreen/HeldWithoutCase. */
interface HeldPrescreenQueue
{
    public function enqueue(array $request): array;
}
