<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachmentKind (owner: files); disposition pending:B3.1 (A2.4). */
enum AttachmentKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Other = 'other';
}
