<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / receipts. */
class Receipt extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'receipts',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_receipts',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => false,
        'key_policy' => 'uuid7',
        'casts' => [
            'actor_kind' => 'string',
            'actor_ref' => 'string',
            'command_key' => 'string',
            'digest' => 'string',
            'guard_context' => 'string',
            'id' => 'string',
            'namespace' => 'string',
            'on_behalf_of' => 'string',
            'outcome' => 'string',
            'problem' => 'string',
            'resource' => 'array',
            'revision' => 'integer',
        ],
    ];
}
