<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum AbsenceExcuseKind: string
{
    case MedicalCertificate = 'medical_certificate';
    case ParentNote = 'parent_note';
    case Order = 'order';
    case None = 'none';
}
