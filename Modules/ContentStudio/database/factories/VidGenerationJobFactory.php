<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use AiCore\Domain\Models\AiTask;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VidGenerationJob> */
final class VidGenerationJobFactory extends Factory
{
    protected $model = VidGenerationJob::class;

    public function forModule(CntModule $module): static
    {
        return $this->state(fn (): array => ['module_id' => $module->id]);
    }

    public function definition(): array
    {
        return [
            'module_id' => CntModule::factory(),
            'scene_id' => null,
            'job_type' => VidJobType::VideoGen->value,
            'provider_adapter' => FakeVideoGenAdapter::ADAPTER_NAME,
            'status' => VidJobStatus::Queued->value,
            'attempt' => 1,
            'ai_task_id' => AiTask::factory(),
            'output_asset_id' => null,
        ];
    }
}
