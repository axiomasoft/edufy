<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Platform\Contracts\AuditRetention;

final readonly class AuditLogRetainHandler implements AuditRetention, ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08 §0.3: история аудита переживает удаление данных для доказательства исполнения.');
    }
}
