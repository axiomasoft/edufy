<?php

declare(strict_types=1);

namespace Files\Infrastructure;

use Vaulter\Attributes\EventSpec;
use Vaulter\Attributes\Label;
use Vaulter\Events\Concerns\DescribesEvent;
use Vaulter\Events\EventTypeContract;

enum FilesDocumentActivity: string implements EventTypeContract
{
    use DescribesEvent;

    #[Label('Document downloaded')]
    #[EventSpec(
        subject: 'node',
        data: ['grant_id' => 'string', 'revision_id' => 'string', 'caller_service' => 'string', 'purpose' => 'string'],
        activity: true,
        external: false,
        journal: null,
        description: 'An actor redeemed a Files stream grant for an exact document revision.',
    )]
    case Downloaded = 'document.downloaded';
}
