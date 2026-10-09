<?php

declare(strict_types=1);

namespace AiCore\Contracts\Enums;

enum AgentAutonomy: string
{
    case Auto = 'auto';
    case Confirm = 'confirm';
    case Assist = 'assist';
}
