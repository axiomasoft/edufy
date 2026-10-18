<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/FileVisibility (owner: files); owning Files protocol pending. */
enum FileVisibility: string
{
    case Private = 'private';
    case Participants = 'participants';
    case School = 'school';
    case Public = 'public';
}
