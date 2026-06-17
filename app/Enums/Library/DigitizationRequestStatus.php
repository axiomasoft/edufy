<?php

declare(strict_types=1);

namespace App\Enums\Library;

/**
 * Статус заявки на оцифровку нового учебника: от подачи и модерации до запуска
 * в обработку и завершения.
 */
enum DigitizationRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case InProcessing = 'in_processing';
    case Completed = 'completed';
}
