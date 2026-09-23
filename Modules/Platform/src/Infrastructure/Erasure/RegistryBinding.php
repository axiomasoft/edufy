<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Erasure;

use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\ErasureRequest;

final readonly class RegistryBinding
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    public function register(): void
    {
        $this->registry->registerErasure(contour: 'audit_log', handler: AuditLogRetainHandler::class, models: [AuditLog::class, ErasureRequest::class], retentionBasis: 'DP-08 §0.3: доказательства исполнения заявки на удаление.');
    }
}
