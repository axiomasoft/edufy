<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Exact Identity consent grouping: a school grant never substitutes for a platform grant, or vice versa. */
enum ConsentScope: string
{
    case Platform = 'platform';
    case School = 'school';
}
