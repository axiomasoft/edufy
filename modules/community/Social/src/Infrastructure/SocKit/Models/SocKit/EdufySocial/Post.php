<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Models\SocKit\EdufySocial;

use Illuminate\Database\Eloquent\Relations\HasMany;
use SocKit\Schema\PanelModel;

/** Consumer-owned persistence model for edufy.social / posts. */
class Post extends PanelModel
{
    public const array BINDING = [
        'panel' => 'edufy.social',
        'entity' => 'posts',
        'connection' => 'community',
        'schema' => 'community',
        'table' => 'soc_posts',
        'primary' => [
            0 => 'id',
        ],
        'key_type' => 'string',
        'incrementing' => false,
        'timestamps' => true,
        'key_policy' => 'uuid7',
        'casts' => [
            'audience' => 'array',
            'author_ref' => 'string',
            'body' => 'string',
            'body_format' => 'string',
            'consent_generation' => 'integer',
            'content_state' => 'string',
            'created_at' => 'immutable_datetime',
            'erased_at' => 'immutable_datetime',
            'host_key' => 'string',
            'host_type' => 'string',
            'id' => 'string',
            'installation' => 'string',
            'media_refs' => 'array',
            'panel' => 'string',
            'privacy_revision' => 'integer',
            'publication_state' => 'string',
            'published_at' => 'immutable_datetime',
            'revision' => 'integer',
            'safety_generation' => 'integer',
            'surface_digest' => 'string',
            'surface_incarnation' => 'integer',
            'surface_kind' => 'string',
            'updated_at' => 'immutable_datetime',
            'visibility' => 'string',
        ],
    ];

    /** @return HasMany<PostRevision, $this> */
    public function postRevisionsPost(): HasMany
    {
        return $this->hasMany(related: PostRevision::class, foreignKey: 'post_id', localKey: 'id');
    }
}
