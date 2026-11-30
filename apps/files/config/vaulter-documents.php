<?php

declare(strict_types=1);

use Vaulter\Documents\Types\MarkdownDocumentType;
use Vaulter\Documents\Types\RichTextDocumentType;

return [
    'types' => [RichTextDocumentType::class, MarkdownDocumentType::class],
    'default_type' => 'vaulter/rich-text',
    'comments' => ['enabled' => true],
];
