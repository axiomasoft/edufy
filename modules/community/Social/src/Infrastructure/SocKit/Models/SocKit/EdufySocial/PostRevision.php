<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / post_revisions. */
class PostRevision extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'post_revisions',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_post_revisions',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => false,
        'key_policy' => 'uuid7',
        'casts' => [
            'action' => 'string',
            'actor_ref' => 'string',
            'audience' => 'array',
            'body' => 'string',
            'body_format' => 'string',
            'created_at' => 'immutable_datetime',
            'id' => 'string',
            'media_refs' => 'array',
            'post_id' => 'string',
            'privacy_revision' => 'integer',
            'publication_state' => 'string',
            'reason' => 'string',
            'revision' => 'integer',
            'visibility' => 'string',
        ],
    ];

    /** @return BelongsTo<Post, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(related: Post::class, foreignKey: 'post_id', ownerKey: 'id');
    }
}
