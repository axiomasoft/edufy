<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

/** Weighting formula used when aggregating term mark leaves. */
enum TermWeightingMode: string
{
    case MarkAndCategoryWeight = 'mark_and_category_weight';
    case CategoryWeightOnly = 'category_weight_only';
    case SimpleAverage = 'simple_average';
}
