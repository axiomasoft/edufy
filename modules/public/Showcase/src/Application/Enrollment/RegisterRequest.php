<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Showcase\Contracts\ShowcaseWriter;

final readonly class RegisterRequest
{
    public function __construct(private ShowcaseWriter $writer) {}

    public function execute(
        string $siteId,
        string $parentName,
        string $phone,
        string $actorId,
        ?string $email = null,
        ?int $childGrade = null,
        ?string $comment = null,
        ?string $studentUserId = null,
    ): string {
        return $this->writer->registerRequest(
            siteId: $siteId,
            parentName: $parentName,
            phone: $phone,
            actorId: $actorId,
            email: $email,
            childGrade: $childGrade,
            comment: $comment,
            studentUserId: $studentUserId,
        );
    }
}
