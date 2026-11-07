<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @extends Factory<AiTaskPayload> */
final class AiTaskPayloadFactory extends Factory
{
    protected $model = AiTaskPayload::class;

    public function definition(): array
    {
        return [
            'ai_task_id' => AiTask::factory(),
            'input' => ['prompt' => fake()->sentence()],
            'output' => null,
            'created_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null): AiTaskPayload
    {
        $attributes = $this->state($attributes)->raw();
        $id = $attributes['id'] ?? (string) Str::uuid7();
        $createdAt = $attributes['created_at'] ?? now();

        DB::table('ai_task_payloads')->insert([
            'id' => $id,
            'ai_task_id' => $attributes['ai_task_id'],
            'student_id' => $attributes['student_id'] ?? null,
            'input' => json_encode($attributes['input'], JSON_THROW_ON_ERROR),
            'output' => isset($attributes['output']) ? json_encode($attributes['output'], JSON_THROW_ON_ERROR) : null,
            'created_at' => $createdAt,
        ]);

        return AiTaskPayload::query()
            ->where('id', $id)
            ->where('created_at', $createdAt)
            ->firstOrFail();
    }
}
