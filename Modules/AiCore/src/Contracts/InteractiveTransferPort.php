<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface InteractiveTransferPort
{
    public function invoke(string $adapterName, string $kind, string $body): void;
}
