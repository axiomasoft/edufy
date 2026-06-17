<?php

declare(strict_types=1);

namespace App\Enums\Library;

/**
 * Статус обработки цифрового учебника в конвейере. Общий enum для двух стадий:
 * processing_status (OCR/VLM-разбор) и vectorization_status (генерация эмбеддингов).
 */
enum ProcessingStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Ready = 'ready';
    case Failed = 'failed';
}
