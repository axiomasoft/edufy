<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum EducationDocumentKind: string
{
    case Certificate = 'certificate';
    case Duplicate = 'duplicate';
    case AppendixDuplicate = 'appendix_duplicate';
}
