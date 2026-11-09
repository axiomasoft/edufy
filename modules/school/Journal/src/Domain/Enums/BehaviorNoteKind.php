<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum BehaviorNoteKind: string
{
    case Praise = 'praise';
    case Remark = 'remark';
    case Incident = 'incident';
    case Observation = 'observation';
}
