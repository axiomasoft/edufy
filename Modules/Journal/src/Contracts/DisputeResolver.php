<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface DisputeResolver
{
    public function authorize(string $actorId, string $gradedBy, ?string $classId): void;
}
