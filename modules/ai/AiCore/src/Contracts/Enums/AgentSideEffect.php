<?php

declare(strict_types=1);

namespace AiCore\Contracts\Enums;

enum AgentSideEffect: string
{
    case Read = 'read';
    case Draft = 'draft';
    case Write = 'write';
}
