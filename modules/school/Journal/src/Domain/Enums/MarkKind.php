<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum MarkKind: string
{
    case Current = 'current';
    case Homework = 'homework';
    case Test = 'test';
    case Quiz = 'quiz';
    case Term = 'term';
    case Year = 'year';
    case Exam = 'exam';
}
