<?php

declare(strict_types=1);

namespace Social\Domain\Enums;

enum PostMetaKind: string
{
    case Post = 'post';
    case News = 'news';
    case Achievement = 'achievement';
    case Poll = 'poll';
}
