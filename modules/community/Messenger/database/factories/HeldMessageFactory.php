<?php

declare(strict_types=1);

namespace Messenger\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Messenger\Domain\Models\HeldMessage;

/** @extends Factory<HeldMessage> */
final class HeldMessageFactory extends Factory
{
    protected $model = HeldMessage::class;

    public function definition(): array
    {
        return [
            'chatom_channel_ref' => 'ch-ref',
            'sender_id' => (string) Str::uuid7(),
            'verdict' => 'queue_to_human',
            'report_id' => (string) Str::uuid7(),
        ];
    }
}
