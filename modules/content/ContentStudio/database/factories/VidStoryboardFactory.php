<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VidStoryboard> */
final class VidStoryboardFactory extends Factory
{
    protected $model = VidStoryboard::class;

    public function definition(): array
    {
        return [
            'module_id' => CntModule::factory(),
            'script_id' => CntScript::factory(),
            'status' => 'draft',
        ];
    }
}
