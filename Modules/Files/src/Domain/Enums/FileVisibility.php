<?php

declare(strict_types=1);

namespace Files\Domain\Enums;

enum FileVisibility: string
{
    case Private = 'private';
    case Participants = 'participants';
    case School = 'school';
    case Public = 'public';
}
