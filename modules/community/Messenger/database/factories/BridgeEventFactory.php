<?php

declare(strict_types=1);

namespace Messenger\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Messenger\Domain\Models\BridgeEvent;

/** @extends Factory<BridgeEvent> */
final class BridgeEventFactory extends Factory
{
    protected $model = BridgeEvent::class;

    public function definition(): array
    {
        return [
            'event_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'event' => 'post.published',
            'subject_public_id' => 'subj',
            'occurred_at' => now('UTC'),
            'status' => 'delivered',
            'created_at' => now('UTC'),
        ];
    }
}
