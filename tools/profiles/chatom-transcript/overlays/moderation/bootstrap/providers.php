<?php

declare(strict_types=1);

use Edufy\Kernel\KernelServiceProvider;
use Edufy\Outbox\OutboxServiceProvider;
use Moderation\ModerationServiceProvider;
use Moderation\Tests\Fixtures\ChatomPrescreenProvider;

require_once dirname(__DIR__, 3).'/modules/moderation/Moderation/tests/Fixtures/ChatomPrescreenProvider.php';

// Explicit isolated owner composition. The three ordinary providers retain their order and behavior.
return [
    KernelServiceProvider::class,
    OutboxServiceProvider::class,
    ModerationServiceProvider::class,
    ChatomPrescreenProvider::class,
];
