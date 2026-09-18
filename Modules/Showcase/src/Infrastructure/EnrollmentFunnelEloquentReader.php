<?php

declare(strict_types=1);

namespace Showcase\Infrastructure;

use Showcase\Contracts\EnrollmentFunnelReader;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;

final readonly class EnrollmentFunnelEloquentReader implements EnrollmentFunnelReader
{
    public function pendingRequestCount(string $schoolId): int
    {
        return EnrollmentRequest::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereIn(column: 'status', values: [
                EnrollmentRequestStatus::New->value,
                EnrollmentRequestStatus::Contacted->value,
            ])
            ->count();
    }
}
