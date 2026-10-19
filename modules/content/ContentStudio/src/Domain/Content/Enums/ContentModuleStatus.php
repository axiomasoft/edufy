<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum ContentModuleStatus: string
{
    case Decomposed = 'decomposed';
    case Scripted = 'scripted';
    case Storyboarded = 'storyboarded';
    case Generating = 'generating';
    case ConsistencyChecked = 'consistency_checked';
    case Assembled = 'assembled';
    case QaPending = 'qa_pending';
    case Published = 'published';
    case Rejected = 'rejected';
    case Archived = 'archived';
}
