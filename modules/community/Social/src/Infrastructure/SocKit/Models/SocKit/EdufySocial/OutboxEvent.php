<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / outbox. */
class OutboxEvent extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'outbox',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_outbox',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => false,
        'key_policy' => 'uuid7',
        'casts' => [
            'deliveries' => 'array',
            'digest' => 'string',
            'envelope' => 'string',
            'event_id' => 'string',
            'host_key' => 'string',
            'host_type' => 'string',
            'id' => 'string',
            'incarnation' => 'integer',
            'installation' => 'string',
            'kind' => 'string',
            'panel' => 'string',
            'source_generation' => 'string',
        ],
    ];
}
