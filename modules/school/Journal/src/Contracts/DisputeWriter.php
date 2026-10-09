<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface DisputeWriter
{
    public function open(string $markId, string $reason, string $actorId): DisputeResult;

    public function review(string $disputeId, string $actorId): DisputeResult;

    public function resolve(string $disputeId, string $outcome, string $resolution, string $actorId): DisputeResult;
}
