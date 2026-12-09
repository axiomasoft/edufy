<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Onboarding;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\OutboxWriter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SchoolOrg\Domain\Enums\SchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind;
use SchoolOrg\Domain\Events\SchoolBillingProfileChanged;
use SchoolOrg\Domain\Models\School;

final readonly class UpdateSchoolBillingMode
{
    public function __construct(
        private TenantContext $tenant,
        private EventRegistry $events,
        private OutboxWriter $outbox,
    ) {}

    public function execute(
        string $schoolId,
        SchoolOwnershipKind $ownershipKind,
        SchoolBillingMode $billingMode,
        string $changedBy,
        ?int $expectedRevision = null,
    ): School {
        $billingMode->assertCompatibleWith($ownershipKind);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), fn (): School => DB::transaction(
            function () use ($schoolId, $ownershipKind, $billingMode, $changedBy, $expectedRevision): School {
                DB::statement("SET LOCAL lock_timeout = '2s'");
                $school = School::query()->lockForUpdate()->findOrFail($schoolId);
                if ($expectedRevision !== null && $school->billing_profile_revision !== $expectedRevision) {
                    throw new BillingProfileRevisionConflictException($expectedRevision, $school->billing_profile_revision);
                }

                $previousOwnership = $school->ownership_kind;
                $previousBillingMode = $school->billing_mode;
                School::query()->whereKey($school->id)->increment('billing_profile_revision', 1, [
                    'billing_classification_status' => 'classified',
                    'ownership_kind' => $ownershipKind->value,
                    'billing_mode' => $billingMode->value,
                    'billing_profile_classified_at' => DB::raw('clock_timestamp()'),
                ]);
                $school->refresh();
                $classifiedAt = $school->billing_profile_classified_at;

                $this->outbox->append(new SchoolBillingProfileChanged(
                    tenant: $this->tenant,
                    registry: $this->events,
                    payload: [
                        'school_id' => $school->id,
                        'billing_classification_status' => $school->billing_classification_status,
                        'ownership_kind' => $ownershipKind->value,
                        'billing_mode' => $billingMode->value,
                        'previous_ownership_kind' => $previousOwnership?->value,
                        'previous_billing_mode' => $previousBillingMode?->value,
                        'billing_profile_revision' => $school->billing_profile_revision,
                        'changed_by' => $changedBy,
                        'occurred_at' => $classifiedAt->toISOString(),
                    ],
                    actor: ['type' => 'user', 'id' => $changedBy],
                    occurredAt: $classifiedAt,
                ));

                return $school;
            },
        ));
    }
}

final class BillingProfileRevisionConflictException extends RuntimeException
{
    public function __construct(int $expected, int $actual)
    {
        parent::__construct("Expected billing profile revision {$expected}, found {$actual}.");
    }
}
