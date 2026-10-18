<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/FileVisibility (owner: files); calls stay within the files owner boundary. */
enum FileVisibility: string
{
    case Private = 'private';
    case Participants = 'participants';
    case School = 'school';
    case Public = 'public';
}
