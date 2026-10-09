<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Enums;

enum KbEditionKind: string
{
    case Original = 'original';
    case RevisedEdition = 'revised_edition';
    case Translation = 'translation';
    case Compilation = 'compilation';
}
