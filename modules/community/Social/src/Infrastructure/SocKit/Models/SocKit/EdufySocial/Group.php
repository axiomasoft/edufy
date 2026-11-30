<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use Illuminate\Database\Eloquent\Relations\HasMany;
use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / groups. */
class Group extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'groups',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_groups',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => true,
        'key_policy' => 'uuid7',
        'casts' => [
            'created_at' => 'immutable_datetime',
            'host_key' => 'string',
            'host_type' => 'string',
            'id' => 'string',
            'installation' => 'string',
            'join_policy' => 'string',
            'membership_generation' => 'integer',
            'name' => 'string',
            'panel' => 'string',
            'revision' => 'integer',
            'surface_digest' => 'string',
            'surface_incarnation' => 'integer',
            'surface_kind' => 'string',
            'updated_at' => 'immutable_datetime',
            'visibility' => 'string',
        ],
    ];

    /** @return HasMany<GroupMember, $this> */
    public function groupMembersGroup(): HasMany
    {
        return $this->hasMany(related: GroupMember::class, foreignKey: 'group_id', localKey: 'id');
    }
}
