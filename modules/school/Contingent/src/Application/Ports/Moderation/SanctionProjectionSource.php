<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Moderation;

/** Prepared directory export only; these grants are separate from the teaching decision API. */
interface SanctionProjectionSource
{
    public function snapshot(?string $schoolId, ?string $continuation, int $pageSize): array;

    public function changes(?string $schoolId, string $cursor, int $pageSize): array;
}
