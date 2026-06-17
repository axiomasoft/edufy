<?php

declare(strict_types=1);

namespace App\Enums\Library;

/**
 * Статус выполнения фоновой задачи оцифровки в очереди.
 */
enum DigitizationJobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
