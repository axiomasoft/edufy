<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / tombstones. */
class Tombstone extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'tombstones',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_tombstones',
        'primary' => [
            0 => 'installation',
            1 => 'panel',
            2 => 'kind',
            3 => 'host_type',
            4 => 'host_key',
            5 => 'incarnation',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => false,
        'key_policy' => 'composite',
        'casts' => [
            'deleted_at' => 'immutable_datetime',
            'host_key' => 'string',
            'host_type' => 'string',
            'incarnation' => 'integer',
            'installation' => 'string',
            'kind' => 'string',
            'max_revision' => 'integer',
            'panel' => 'string',
            'source_generation' => 'integer',
            'surface_id' => 'string',
        ],
    ];
}
