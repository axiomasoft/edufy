<?php

declare(strict_types=1);

namespace App\Models\Library;

use Database\Factories\Library\TextbookPageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Отдельная страница оцифрованного учебника, индексируется парой (digital_textbook_id, page_number).
 * Основной паттерн доступа: ученик называет номер страницы — система мгновенно отдаёт её структуру
 * (теория, задачи, формулы) ИИ для контекстного ответа.
 */
#[Table(name: 'lib_pages')]
#[Fillable([
    'digital_textbook_id', 'page_number', 'content_text', 'content_json', 'tasks',
    'topics', 'section_title', 'has_formulas', 'has_figures', 'confidence_score',
])]
final class TextbookPage extends Model
{
    /** @use HasFactory<TextbookPageFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page_number' => 'integer',
            'content_json' => 'array',
            'tasks' => 'array',
            'topics' => 'array',
            'has_formulas' => 'boolean',
            'has_figures' => 'boolean',
            'confidence_score' => 'float',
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
