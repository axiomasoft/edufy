<?php

declare(strict_types=1);

namespace Edufy\Kernel\Scope;

enum ScopeMode: string
{
    case Single = 'single';
    case Hierarchy = 'hierarchy';
    case Platform = 'platform';
}
