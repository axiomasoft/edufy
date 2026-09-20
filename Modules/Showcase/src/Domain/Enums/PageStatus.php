<?php

declare(strict_types=1);

namespace Showcase\Domain\Enums;

enum PageStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
