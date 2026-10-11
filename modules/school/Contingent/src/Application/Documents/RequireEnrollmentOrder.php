<?php

declare(strict_types=1);

namespace Contingent\Application\Documents;

use Contingent\Contracts\EnrollmentException;
use Contingent\Domain\Models\EnrollmentOrder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;

final readonly class RequireEnrollmentOrder
{
    public function __construct(private TenantContext $tenant) {}

    public function id(?string $orderId, string $schoolId): string
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($orderId === null || ! Str::isUuid($orderId)
            || ! EnrollmentOrder::query()->whereKey($orderId)->where('school_id', $schoolId)->lockForUpdate()->exists()) {
            throw new EnrollmentException('enrollment-order-unavailable');
        }

        return $orderId;
    }
}
