<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/FileVisibility (owner: files); owner protocol integration pending. */
enum FileVisibility: string
{
    case Private = 'private';
    case Participants = 'participants';
    case School = 'school';
    case Public = 'public';
}
