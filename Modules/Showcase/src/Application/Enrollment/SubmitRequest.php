<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Showcase\Contracts\ShowcaseWriter;

final readonly class SubmitRequest
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(
        string $siteId,
        string $parentName,
        string $phone,
        ?string $email = null,
        ?string $comment = null,
        ?string $studentUserId = null,
        ?string $actorId = null,
    ): string {
        return $this->writer->submitRequest(
            siteId: $siteId,
            parentName: $parentName,
            phone: $phone,
            email: $email,
            comment: $comment,
            studentUserId: $studentUserId,
            actorId: $actorId,
        );
    }
}
