<?php

declare(strict_types=1);

namespace Files\Domain\Enums;

/** Canonical reason blocking deletion/purge under retention custody rules. */
enum RetentionHoldReason: string
{
    case Investigation = 'investigation';
    case AcademicArchive = 'academic_archive';
    case LegalHold = 'legal_hold';

    /** @return list<string> */
    #[\NoDiscard]
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
