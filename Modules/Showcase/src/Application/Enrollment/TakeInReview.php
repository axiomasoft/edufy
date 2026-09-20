<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Showcase\Contracts\ShowcaseWriter;

final readonly class TakeInReview
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(string $requestId, string $actorId): void
    {
        $this->writer->takeInReview(requestId: $requestId, actorId: $actorId);
    }
}
