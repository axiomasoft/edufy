<?php

declare(strict_types=1);

namespace Government\Domain\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\Concerns\PurgesRowsByRetentionDays;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Platform\RetentionDays;
use Government\Domain\Models\MinistryStaff;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

final class MinistryStaffRetentionHandler
{
    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->register(model: MinistryStaff::class, policy: MinistryStaffRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'gov_ministry_staff',
            handler: MinistryStaffErasureHandler::class,
            models: [MinistryStaff::class],
            retentionBasis: 'Аудируемость полномочий чиновника (idt_ministry_staff); срок хранения — gov.ministry_staff_retention_days (вердикт P0.13, до вердикта пол = 0).',
        );
    }
}

final readonly class MinistryStaffRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(private RetentionDays|\Closure|null $retention = null) {}

    public function model(): string
    {
        return MinistryStaff::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'gov.ministry_staff_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention', 'revoked_membership_only'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        RuntimeOwnerAdmission::requireFor('government.lifecycle.staff_retention', null);
        $days = RuntimeOwnerAdmission::resolveCollaborator($this->retention, RetentionDays::class)->days(key: $this->settingKey());
        if ($days <= 0) {
            return new RetentionResult;
        }

        return $this->purgeRows(
            modelClass: MinistryStaff::class,
            days: $days,
            at: $at,
            timestampColumn: 'revoked_at',
            extraFilter: static function (EloquentBuilder $query): void {
                $query->whereNotNull('revoked_at');
            },
        );
    }
}

final readonly class MinistryStaffErasureHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        RuntimeOwnerAdmission::requireFor('government.lifecycle.staff_erasure', null);
        $deleted = MinistryStaff::query()
            ->where(column: 'user_id', operator: '=', value: $subjectUserId)
            ->delete();

        return new ErasureReport(
            action: 'anonymize',
            counts: ['memberships_removed' => is_int($deleted) ? $deleted : 0],
        );
    }
}
