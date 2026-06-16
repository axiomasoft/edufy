<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Revoltify\Subscriptionify\Enums\FeatureType;
use Revoltify\Subscriptionify\Enums\Interval;
use Revoltify\Subscriptionify\Models\Feature;
use Revoltify\Subscriptionify\Models\Plan;

/**
 * Baseline subscription plans (free/pro/business) and subscriptionify feature
 * quotas. Consumable features reset monthly; seats are a hard limit; the rest
 * are toggles. Replace the feature set with the real product tiers.
 */
class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $aiRequests = Feature::create(['name' => 'AI Requests', 'slug' => 'ai-requests', 'type' => FeatureType::Consumable]);
        $seats = Feature::create(['name' => 'Seats', 'slug' => 'seats', 'type' => FeatureType::Limit]);
        $apiAccess = Feature::create(['name' => 'API Access', 'slug' => 'api-access', 'type' => FeatureType::Toggle]);
        $prioritySupport = Feature::create(['name' => 'Priority Support', 'slug' => 'priority-support', 'type' => FeatureType::Toggle]);

        // value = 0 → unlimited; consumable features reset monthly
        $monthly = ['reset_period' => 1, 'reset_interval' => Interval::Month->value];
        $on = ['value' => 1];

        $free = Plan::create(['name' => 'Free', 'slug' => 'free', 'is_free' => true, 'sort_order' => 1]);
        $free->features()->attach($aiRequests, ['value' => 20, ...$monthly]);
        $free->features()->attach($seats, ['value' => 1]);

        $pro = Plan::create([
            'name' => 'Pro',
            'slug' => 'pro',
            'billing_period' => 1,
            'billing_interval' => Interval::Month,
            'trial_days' => 7,
            'sort_order' => 2,
        ]);
        $pro->features()->attach($aiRequests, ['value' => 500, ...$monthly]);
        $pro->features()->attach($seats, ['value' => 5]);
        $pro->features()->attach($apiAccess, $on);

        $business = Plan::create([
            'name' => 'Business',
            'slug' => 'business',
            'billing_period' => 1,
            'billing_interval' => Interval::Month,
            'sort_order' => 3,
        ]);
        $business->features()->attach($aiRequests, ['value' => 0, ...$monthly]);
        $business->features()->attach($seats, ['value' => 0]);
        $business->features()->attach($apiAccess, $on);
        $business->features()->attach($prioritySupport, $on);
    }
}
