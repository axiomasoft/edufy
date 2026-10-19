<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachmentKind (owner: files); owner protocol integration pending. */
enum AttachmentKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Other = 'other';
}
