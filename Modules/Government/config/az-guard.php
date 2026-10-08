<?php

declare(strict_types=1);

use Government\Authorization\GovPanelProvider;

return [
    'panels' => [GovPanelProvider::class],
    'default_panel' => null,
    'strict_panels' => true,
    'prune_expired_daily' => false,
];
