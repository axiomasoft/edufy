<?php

declare(strict_types=1);

namespace Platform\Application\Erasure;

use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Domain\Models\ErasureRequest;

final readonly class SubmitErasureRequest
{
    public function __construct(private LifecycleCoordinator $coordinator, private TenantContext $tenant) {}

    public function execute(string $subjectUserId, string $requestedBy): ErasureRequest
    {
        return $this->coordinator->submit(
            subjectUserId: $subjectUserId,
            requestedBy: $requestedBy,
            purpose: 'erasure',
            scope: ['type' => $this->tenant->key()->type, 'id' => $this->tenant->key()->id],
            schoolId: $this->tenant->key()->storedId(),
        );
    }
}
