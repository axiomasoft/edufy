<?php

declare(strict_types=1);

namespace Messenger\Database\Seeders;

use Illuminate\Database\Seeder;
use Messenger\Application\Policies\PlatformPolicyCatalog;
use Messenger\Domain\Models\MessagePolicy;

final class MessengerPolicySeeder extends Seeder
{
    public function run(): void
    {
        foreach (PlatformPolicyCatalog::rows() as $row) {
            MessagePolicy::query()->updateOrCreate(
                attributes: [
                    'school_id' => null,
                    'actor_role' => $row['actor_role'],
                    'target_role' => $row['target_role'],
                ],
                values: [
                    'permission' => $row['permission'],
                    'min_target_age' => $row['min_target_age'],
                ],
            );
        }
    }
}
