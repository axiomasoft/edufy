<?php

declare(strict_types=1);

namespace Analytics\Domain\Enums;

/** Completeness level reported for authoritative school facts aggregates. */
enum FactsCompleteness: string
{
    case Complete = 'complete';
    case Partial = 'partial';
    case UnknownBefore = 'unknown_before';
}
