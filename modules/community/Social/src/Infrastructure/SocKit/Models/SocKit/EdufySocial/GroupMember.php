<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / group_members. */
class GroupMember extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'group_members',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_group_members',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => true,
        'key_policy' => 'uuid7',
        'casts' => [
            'actor_digest' => 'string',
            'actor_ref' => 'string',
            'consent_generation' => 'integer',
            'consent_token' => 'string',
            'created_at' => 'immutable_datetime',
            'group_id' => 'string',
            'id' => 'string',
            'revision' => 'integer',
            'role' => 'string',
            'state' => 'string',
            'updated_at' => 'immutable_datetime',
        ],
    ];

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(related: Group::class, foreignKey: 'group_id', ownerKey: 'id');
    }
}
