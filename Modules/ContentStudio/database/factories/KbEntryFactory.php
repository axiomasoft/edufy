<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Identity\Database\Factories\UserRecords;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KbEntry> */
final class KbEntryFactory extends Factory
{
    protected $model = KbEntry::class;

    public function definition(): array
    {
        return [
            'topic_id' => KbTopic::factory(),
            'source_id' => null,
            'scope_type' => null,
            'scope_id' => null,
            'mode' => KbEntryMode::Additive->value,
            'version' => 1,
            'content' => ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['text' => fake()->sentence()]]]],
            'status' => KbEntryStatus::Draft->value,
            'created_by' => User::factory(),
        ];
    }

    public function published(?User $moderator = null): static
    {
        return $this->state(function (array $attributes) use ($moderator): array {
            $moderatorId = $moderator !== null ? $moderator->id : UserRecords::create()->id;

            return [
                'status' => KbEntryStatus::Published->value,
                'moderated_by' => $moderatorId,
                'moderated_at' => now('UTC'),
            ];
        });
    }
}
