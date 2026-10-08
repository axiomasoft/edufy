<?php

declare(strict_types=1);

use SchoolOrg\Infrastructure\Authorization\AppPanelProvider;

return [
    'panels' => [AppPanelProvider::class],
    'default_panel' => null,
    'strict_panels' => true,
    'prune_expired_daily' => false,
];
