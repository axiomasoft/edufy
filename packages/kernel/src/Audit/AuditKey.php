<?php

declare(strict_types=1);

namespace Edufy\Kernel\Audit;

use DateTimeImmutable;

final readonly class AuditKey
{
    public function __construct(public int $id, public DateTimeImmutable $createdAt) {}
}
