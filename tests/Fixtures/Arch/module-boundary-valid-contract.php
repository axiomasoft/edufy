<?php

declare(strict_types=1);

namespace Journal\Fixtures;

use Contingent\Contracts\TransferNotifier;

final class ValidContractImport
{
    public function __construct(public TransferNotifier $notifier) {}
}
