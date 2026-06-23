<?php

declare(strict_types=1);

namespace Database\Factories\Audit;

use App\Models\Audit\AuditLog;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'actor_id' => User::factory(),
            'action' => fake()->randomElement([
                'consent.granted', 'consent.revoked', 'role.granted',
                'crisis.detected', 'session.force_closed', 'subscription.cancelled',
            ]),
            'object_type' => null,
            'object_id' => null,
            'payload' => null,
            'ip' => fake()->ipv4(),
        ];
    }
}
