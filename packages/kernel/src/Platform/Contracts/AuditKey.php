<?php

declare(strict_types=1);

namespace Platform\Contracts;

use DateTimeImmutable;

final readonly class AuditKey
{
    public function __construct(public int $id, public DateTimeImmutable $createdAt) {}
}
