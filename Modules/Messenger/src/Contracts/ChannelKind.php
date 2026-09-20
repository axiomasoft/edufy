<?php

declare(strict_types=1);

namespace Messenger\Contracts;

enum ChannelKind: string
{
    case Direct = 'direct';
    case ClassChannel = 'class';
    case Subject = 'subject';
    case Group = 'group';
    case Announcement = 'announcement';
    case Club = 'club';
    case ParentChat = 'parent_chat';
}
