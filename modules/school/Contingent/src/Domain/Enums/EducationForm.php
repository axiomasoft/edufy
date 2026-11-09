<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum EducationForm: string
{
    case FullTime = 'full_time';
    case PartTime = 'part_time';
    case Distance = 'distance';
    case Family = 'family';
    case SelfEducation = 'self_education';
}
