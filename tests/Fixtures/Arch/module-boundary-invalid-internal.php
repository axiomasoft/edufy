<?php

declare(strict_types=1);

namespace Journal\Fixtures;

use Contingent\Domain\Models\StudentTransfer;

final class InvalidInternalImport
{
    public function __construct(public StudentTransfer $transfer) {}
}
