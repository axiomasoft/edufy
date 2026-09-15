<?php

declare(strict_types=1);

namespace Contingent\Application\Documents;

use Contingent\Domain\Models\EnrollmentOrder;
use Platform\Contracts\TenantContext;

final readonly class RegisterOrder
{
    public function __construct(private TenantContext $tenant) {}

    /** @param array<string, mixed> $attributes */
    public function register(array $attributes): EnrollmentOrder
    {
        return EnrollmentOrder::query()->create(attributes: [...$attributes, 'school_id' => $this->tenant->schoolId()]);
    }
}
