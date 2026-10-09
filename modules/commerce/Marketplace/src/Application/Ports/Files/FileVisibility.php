<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/FileVisibility (owner: files); disposition pending:B3.1 (A2.4). */
enum FileVisibility: string
{
    case Private = 'private';
    case Participants = 'participants';
    case School = 'school';
    case Public = 'public';
}
