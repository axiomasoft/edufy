<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class MessengerMessageRef
{
    public function __construct(public string $ref) {}
}
