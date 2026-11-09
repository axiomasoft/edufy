<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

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
            'created_by' => (string) Str::uuid7(),
        ];
    }

    /** @param  object|string|null  $moderator  moderator account (model with ->id) or account ID; defaults to a fresh UUIDv7 */
    public function published(object|string|null $moderator = null): static
    {
        return $this->state(function (array $attributes) use ($moderator): array {
            $moderatorId = match (true) {
                is_string($moderator) => $moderator,
                is_object($moderator) => (string) $moderator->id,
                default => (string) Str::uuid7(),
            };

            return [
                'status' => KbEntryStatus::Published->value,
                'moderated_by' => $moderatorId,
                'moderated_at' => now('UTC'),
            ];
        });
    }
}
