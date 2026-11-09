<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class DisputeResult
{
    public function __construct(public string $id, public string $status, public bool $correctionRequired, public string $markId) {}
}
