<?php

declare(strict_types=1);

namespace AiCore\Domain\Enums;

enum RecommendationStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
