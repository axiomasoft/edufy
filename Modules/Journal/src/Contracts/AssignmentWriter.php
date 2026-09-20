<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface AssignmentWriter
{
    public function issue(AssignmentInput $input, string $actorId): AssignmentData;
}
