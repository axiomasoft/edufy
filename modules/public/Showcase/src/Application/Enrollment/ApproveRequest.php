<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Showcase\Contracts\ShowcaseWriter;

final readonly class ApproveRequest
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(string $requestId, string $actorId): void
    {
        $this->writer->approve(requestId: $requestId, actorId: $actorId);
    }
}
