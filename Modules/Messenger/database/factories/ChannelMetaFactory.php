<?php

declare(strict_types=1);

namespace Messenger\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Messenger\Domain\Models\ChannelMeta;

/** @extends Factory<ChannelMeta> */
final class ChannelMetaFactory extends Factory
{
    protected $model = ChannelMeta::class;

    public function definition(): array
    {
        return [
            'chatom_channel_ref' => 'ch-ref',
            'kind' => 'class',
        ];
    }
}
