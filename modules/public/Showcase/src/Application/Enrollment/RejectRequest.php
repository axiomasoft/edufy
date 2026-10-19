<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Showcase\Contracts\ShowcaseWriter;

final readonly class RejectRequest
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(string $requestId, string $actorId, ?string $reason = null): void
    {
        $this->writer->reject(requestId: $requestId, actorId: $actorId, reason: $reason);
    }
}
