<?php

declare(strict_types=1);

use Chatom\Forum\ForumSpaceProvider;
use Illuminate\Database\Eloquent\Model;
use Messenger\Infrastructure\Chatom\ChatomTenantContext;
use Messenger\Infrastructure\Chatom\PrincipalActorProvider;

return [
    'spaces' => [ForumSpaceProvider::class],
    'default_space' => null,
    'route' => [
        'core_enabled' => false,
        'enabled' => false,
    ],
    'actors' => [
        'providers' => [PrincipalActorProvider::class],
        'user_model' => Model::class,
    ],
    'drivers' => [
        'broadcast' => 'null',
        'storage' => 'null',
        'push' => 'null',
        'search' => 'null',
        'presence' => 'array',
    ],
    'tenancy' => ['context' => ChatomTenantContext::class],
    'audit' => ['enabled' => true, 'destination' => 'core.database'],
    'search_projection' => ['destination' => null, 'generation' => 1],
];
