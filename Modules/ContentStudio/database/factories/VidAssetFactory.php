<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VidAsset> */
final class VidAssetFactory extends Factory
{
    protected $model = VidAsset::class;

    public function definition(): array
    {
        return [
            'module_id' => CntModule::factory(),
            'scene_id' => null,
            'asset_type' => VidAssetType::VideoClip->value,
            'storage_ref' => 's3://bucket/'.fake()->uuid(),
            'generation_job_id' => VidGenerationJob::factory(),
        ];
    }
}
