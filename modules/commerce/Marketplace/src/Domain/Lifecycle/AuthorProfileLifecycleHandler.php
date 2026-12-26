<?php

declare(strict_types=1);

namespace Marketplace\Domain\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\Concerns\PurgesRowsByRetentionDays;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Application\Ports\Platform\RetentionDays;
use Marketplace\Domain\Market\Models\MktAuthorProfile;

final class AuthorProfileLifecycleHandler
{
    public const RETENTION_BASIS = 'P0.13 pending: author marketplace profile retention until legal verdict; mechanism active with default 0 days.';

    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->register(model: MktAuthorProfile::class, policy: AuthorProfileRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'mkt_author_profiles',
            handler: AuthorProfileErasureHandler::class,
            models: [MktAuthorProfile::class],
            retentionBasis: self::RETENTION_BASIS,
        );
    }
}

final readonly class AuthorProfileRetentionPolicy implements RetentionPolicy
{
    use PurgesRowsByRetentionDays;

    public function __construct(private RetentionDays|false|null $retention = null) {}

    public function model(): string
    {
        return MktAuthorProfile::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'privacy.mkt_author_profile_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.lifecycle.authorprofileretentionpolicy.purge', 'commerce');
        $days = RuntimeOwnerAdmission::resolveCollaborator($this->retention, RetentionDays::class)->days(key: $this->settingKey());
        if ($days <= 0) {
            return new RetentionResult;
        }

        return $this->purgeRows(
            modelClass: MktAuthorProfile::class,
            days: $days,
            at: $at,
            timestampColumn: 'updated_at',
        );
    }
}

final readonly class AuthorProfileErasureHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.lifecycle.authorprofileerasurehandler.erase', 'commerce');
        $count = MktAuthorProfile::query()
            ->where('user_id', $subjectUserId)
            ->update([
                'display_name' => 'erased',
                'bio' => null,
                'payout_details' => null,
                'verification' => null,
            ]);

        return new ErasureReport(action: 'anonymize', counts: ['profiles_anonymized' => $count]);
    }
}
