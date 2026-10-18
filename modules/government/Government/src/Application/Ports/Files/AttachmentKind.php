<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachmentKind (owner: files); calls stay within the files owner boundary. */
enum AttachmentKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Other = 'other';
}
