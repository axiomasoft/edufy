<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum DebtResolution: string
{
    case RepeatYear = 'repeat_year';
    case AdaptedProgram = 'adapted_program';
    case IndividualPlan = 'individual_plan';
}
