<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

enum HitlPolicy: string
{
    case NONE = 'none';
    case OPTIONAL_PREVIEW = 'optional_preview';
    case REQUIRED_CONFIRMATION_GATE = 'required_confirmation_gate';
}
