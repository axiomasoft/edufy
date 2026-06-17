<?php

declare(strict_types=1);

namespace App\Enums\Library;

/**
 * Тип фоновой задачи конвейера оцифровки: OCR, VLM-разбор структуры, извлечение задач,
 * генерация эмбеддингов.
 */
enum DigitizationJobType: string
{
    case Ocr = 'ocr';
    case VlmParse = 'vlm_parse';
    case TaskExtraction = 'task_extraction';
    case EmbeddingGeneration = 'embedding_generation';
}
