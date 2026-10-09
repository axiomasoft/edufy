<?php

declare(strict_types=1);

namespace Journal\Database\Seeders;

use Illuminate\Database\Seeder;
use Journal\Domain\Models\GradeScale;
use Edufy\Kernel\Tenancy\TenantContext;

final class GradeScalePresetSeeder extends Seeder
{
    public function run(): void
    {
        app(TenantContext::class)->runPlatform(function (): void {
            foreach ([
                'numeric_5' => ['Five-point', ['values' => ['1', '2', '3', '4', '5']]],
                'numeric_10' => ['Ten-point', ['values' => range(1, 10)]],
                'numeric_100' => ['Hundred-point', ['min' => 0, 'max' => 100]],
                'percent' => ['Percent', ['min' => 0, 'max' => 100]],
                'letter' => ['Letter', ['values' => ['A', 'B', 'C', 'D', 'E', 'F']]],
                'pass_fail' => ['Pass/fail', ['values' => ['pass', 'fail']]],
                'custom' => ['Custom', ['values' => []]],
            ] as $scaleType => [$name, $config]) {
                GradeScale::query()->updateOrCreate(
                    attributes: ['school_id' => null, 'scale_type' => $scaleType],
                    values: ['name' => $name, 'config' => $config, 'is_active' => true],
                );
            }
        });
    }
}
