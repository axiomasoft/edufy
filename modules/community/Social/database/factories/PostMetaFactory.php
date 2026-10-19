<?php

declare(strict_types=1);

namespace Social\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Social\Domain\Models\PostMeta;

/** @extends Factory<PostMeta> */
final class PostMetaFactory extends Factory
{
    protected $model = PostMeta::class;

    public function definition(): array
    {
        return [
            'sockit_post_ref' => 'post-ref',
            'kind' => 'post',
        ];
    }
}
