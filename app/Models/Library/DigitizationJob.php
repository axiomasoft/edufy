<?php

declare(strict_types=1);

namespace App\Models\Library;

use App\Enums\Library\DigitizationJobStatus;
use App\Enums\Library\DigitizationJobType;
use Database\Factories\Library\DigitizationJobFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Фоновая задача конвейера оцифровки (OCR, VLM-разбор, извлечение задач, генерация эмбеддингов)
 * для конкретного цифрового учебника. Журнал выполнения с попытками и ошибкой.
 */
#[Table(name: 'lib_digitization_jobs')]
#[Fillable([
    'digital_textbook_id', 'job_type', 'status', 'queue_name', 'attempts',
    'error_message', 'started_at', 'finished_at',
])]
final class DigitizationJob extends Model
{
    /** @use HasFactory<DigitizationJobFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'job_type' => DigitizationJobType::class,
            'status' => DigitizationJobStatus::class,
            'attempts' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DigitalTextbook, $this>
     */
    public function digitalTextbook(): BelongsTo
    {
        return $this->belongsTo(DigitalTextbook::class);
    }
}
