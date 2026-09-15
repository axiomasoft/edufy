<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

enum ContingentPermission: string
{
    case ReadDocuments = 'contingent.documents.read';
}
