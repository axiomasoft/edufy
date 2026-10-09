<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class MarkData
{
    public function __construct(public string $id, public string $rootId, public string $studentId, public string $value, public ?string $correctsMarkId) {}
}
