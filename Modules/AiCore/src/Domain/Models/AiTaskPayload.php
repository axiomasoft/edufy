<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\AiTaskPayloadFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Edufy\Kernel\Lifecycle\PersonalData;

/**
 * @property string $id
 * @property string $ai_task_id
 * @property string|null $student_id
 * @property array<string, mixed> $input
 * @property array<string, mixed>|null $output
 * @property CarbonImmutable $created_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'ai_task_payloads', timestamps: false)]
final class AiTaskPayload extends Model
{
    /** @use HasFactory<AiTaskPayloadFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'output' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function save(array $options = [])
    {
        throw new LogicException('AiTaskPayload — read-oriented partition child; writes go through the task runner.');
    }

    public function delete()
    {
        throw new LogicException('AiTaskPayload — append-only partition child; delete is retention-only.');
    }

    protected static function newFactory(): AiTaskPayloadFactory
    {
        return AiTaskPayloadFactory::new();
    }
}
