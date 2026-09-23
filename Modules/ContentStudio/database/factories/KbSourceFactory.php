<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Knowledge\Enums\KbEditionKind;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\ValueObjects\ExtractionChecklist;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KbSource> */
final class KbSourceFactory extends Factory
{
    protected $model = KbSource::class;

    public function definition(): array
    {
        return [
            'title' => fake()->sentence(4),
            'source_type' => KbSourceType::ExtractedMethodology->value,
            'edition_kind' => KbEditionKind::Original->value,
            'authors' => [],
            'legal_status' => KbLegalStatus::Unreviewed->value,
            'extraction_method' => (new ExtractionChecklist(
                ownWords: true,
                ownExamples: true,
                ownTypology: true,
                multiSourceSynthesis: true,
                noSourceStructureReproduction: true,
            ))->toArray(),
            'created_by' => User::factory(),
        ];
    }
}
