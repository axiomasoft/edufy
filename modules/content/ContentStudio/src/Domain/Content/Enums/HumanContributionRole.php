<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum HumanContributionRole: string
{
    case ScriptApprover = 'script_approver';
    case StoryboardApprover = 'storyboard_approver';
    case QaReviewer = 'qa_reviewer';
    case AgeClassifier = 'age_classifier';
}
