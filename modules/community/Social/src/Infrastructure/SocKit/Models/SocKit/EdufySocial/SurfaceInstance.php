<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / surface_instances. */
class SurfaceInstance extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'surface_instances',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_surface_instances',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => true,
        'key_policy' => 'uuid7',
        'casts' => [
            'created_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'host_key' => 'string',
            'host_type' => 'string',
            'id' => 'string',
            'incarnation' => 'integer',
            'installation' => 'string',
            'kind' => 'string',
            'lifecycle' => 'string',
            'panel' => 'string',
            'privacy_generation' => 'integer',
            'revision' => 'integer',
            'source_generation' => 'integer',
            'updated_at' => 'immutable_datetime',
        ],
    ];
}
