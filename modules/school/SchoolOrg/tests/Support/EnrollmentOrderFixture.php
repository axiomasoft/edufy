<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\StudentTransfer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/** Explicit registry orders for existing successful movement scenarios. */
final class EnrollmentOrderFixture
{
    /** @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function payload(array $payload, string $edge = '', ?string $subjectId = null): array
    {
        if (array_key_exists('order_id', $payload) || array_key_exists('entry_order_id', $payload) || array_key_exists('exit_order_id', $payload)) {
            return $payload;
        }
        $tenant = app(TenantContext::class);
        $schoolId = $tenant->key()->storedId();
        if (str_starts_with($edge, 'transfer.') && $subjectId !== null) {
            $transfer = StudentTransfer::query()->find($subjectId);
            if ($transfer !== null) {
                $schoolId = in_array($edge, ['transfer.accept', 'transfer.cancel'], true) ? $transfer->to_school_id : $transfer->from_school_id;
            }
        }
        if ($schoolId === null) {
            return $payload;
        }
        $id = $tenant->runFor(new TenantKey('school', $schoolId), fn (): string => EnrollmentOrder::factory()->create(['school_id' => $schoolId])->id);

        return ['order_id' => $id, ...$payload];
    }
}
