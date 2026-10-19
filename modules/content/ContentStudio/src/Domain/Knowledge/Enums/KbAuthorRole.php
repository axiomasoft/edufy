<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Enums;

enum KbAuthorRole: string
{
    case Author = 'author';
    case CoAuthor = 'co_author';
    case Illustrator = 'illustrator';
    case Compiler = 'compiler';
}
