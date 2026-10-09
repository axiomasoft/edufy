<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Moderation;

/** A2.5 consumer port (moderation capability, pending:C5.1): enqueue a held-without-case prescreen request (replaces Moderation Application/Prescreen/HeldWithoutCase) */
interface HeldPrescreenQueue
{
    public function enqueue(array $request): array;
}
