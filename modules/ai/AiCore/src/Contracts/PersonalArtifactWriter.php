<?php

declare(strict_types=1);

namespace AiCore\Contracts;

/** Fresh owner authorization before an AI-local atomic write; callbacks never cross a service boundary. */
interface PersonalArtifactWriter
{
    public function write(string $studentId, ?string $schoolId, callable $operation): mixed;
}
