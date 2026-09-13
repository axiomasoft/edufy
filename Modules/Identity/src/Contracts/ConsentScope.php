<?php

declare(strict_types=1);

namespace Identity\Contracts;

enum ConsentScope: string
{
    case Platform = 'platform';
    case School = 'school';
}
