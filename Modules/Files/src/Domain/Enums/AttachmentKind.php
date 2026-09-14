<?php

declare(strict_types=1);

namespace Files\Domain\Enums;

enum AttachmentKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Other = 'other';
}
