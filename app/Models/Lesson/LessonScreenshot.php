<?php

declare(strict_types=1);

namespace App\Models\Lesson;

use App\Enums\Lesson\ScreenshotTrigger;
use App\Models\AI\Session;
use App\Models\AI\VlmResult;
use App\Models\Library\TextbookPage;
use Database\Factories\Lesson\LessonScreenshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Снимок тетради/доски по событию (пауза, голосовой маркер, таймаут, запрос родителя).
 * Само изображение удаляется ≤ 30 сек после VLM-обработки — хранится только image_hash для аудита.
 */
#[Table(name: 'lsn_screenshots')]
#[Fillable([
    'lesson_id', 'ai_session_id', 'taken_at', 'trigger_type', 'image_hash',
    'vlm_result_id', 'page_number', 'textbook_page_id',
])]
final class LessonScreenshot extends Model
{
    /** @use HasFactory<LessonScreenshotFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'taken_at' => 'datetime',
            'trigger_type' => ScreenshotTrigger::class,
            'page_number' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Lesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /** @return BelongsTo<Session, $this> */
    public function aiSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'ai_session_id');
    }

    /** @return BelongsTo<VlmResult, $this> */
    public function vlmResult(): BelongsTo
    {
        return $this->belongsTo(VlmResult::class, 'vlm_result_id');
    }

    /** @return BelongsTo<TextbookPage, $this> */
    public function textbookPage(): BelongsTo
    {
        return $this->belongsTo(TextbookPage::class);
    }
}
