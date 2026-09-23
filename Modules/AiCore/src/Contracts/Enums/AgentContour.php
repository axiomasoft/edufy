<?php

declare(strict_types=1);

namespace AiCore\Contracts\Enums;

enum AgentContour: string
{
    case Confirmable = 'confirmable';
    case Prescreen = 'prescreen';
}
