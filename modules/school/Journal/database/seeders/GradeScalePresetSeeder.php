<?php

declare(strict_types=1);

namespace Journal\Database\Seeders;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Seeder;
use Journal\Domain\Models\GradeScale;

final class GradeScalePresetSeeder extends Seeder
{
    public function run(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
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
