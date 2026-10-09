<?php

declare(strict_types=1);

namespace Messenger\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Messenger\Domain\Models\MessagePolicy;

/** @extends Factory<MessagePolicy> */
final class MessagePolicyFactory extends Factory
{
    protected $model = MessagePolicy::class;

    public function definition(): array
    {
        return [
            'actor_role' => 'teacher',
            'target_role' => 'parent',
            'permission' => 'allowed',
        ];
    }
}
