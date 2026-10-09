<?php

declare(strict_types=1);

use Identity\Infrastructure\Authorization\AdminPanelProvider;
use Identity\Infrastructure\Authorization\ApiPanelProvider;

return [
    'models_namespace' => 'Identity\\Domain\\Models\\',
    'column_names' => ['morph_type' => 'uuid'],
    'panels' => [AdminPanelProvider::class, ApiPanelProvider::class],
    'default_panel' => null,
    'strict_panels' => true,
    'prune_expired_daily' => false,
];
