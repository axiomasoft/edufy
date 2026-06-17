<?php

declare(strict_types=1);

namespace App\Models\Library;

use App\Enums\Library\ProcessingStatus;
use App\Models\Education\Material;
use Database\Factories\Library\DigitalTextbookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Оцифрованная (OCR + VLM-разбор) версия учебного материала. Хранит статус конвейера и
 * векторизации, чтобы ИИ-репетитор знал содержимое заранее, без повторного анализа на каждой сессии.
 */
#[Table(name: 'lib_textbooks')]
#[Fillable([
    'material_id', 'processing_status', 'total_pages', 'processed_pages', 'processing_model',
    'processing_started_at', 'processing_completed_at', 'source_file_url',
    'vectorization_status', 'last_embedded_at',
])]
final class DigitalTextbook extends Model
{
    /** @use HasFactory<DigitalTextbookFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'processing_status' => ProcessingStatus::class,
            'vectorization_status' => ProcessingStatus::class,
            'total_pages' => 'integer',
            'processed_pages' => 'integer',
            'processing_started_at' => 'datetime',
            'processing_completed_at' => 'datetime',
            'last_embedded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return HasMany<TextbookPage, $this>
     */
    public function pages(): HasMany
    {
        return $this->hasMany(TextbookPage::class);
    }
}
